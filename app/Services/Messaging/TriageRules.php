<?php

namespace App\Services\Messaging;

use App\Enums\InboxCategory as C;

/**
 * Word rules. Without Claude they label the message; with Claude they still
 * hold back an approval that is conditional, negated, withdrawn or about more
 * than one piece. They only claim to be sure when exactly one kind of wording
 * is present; anything else goes to a person.
 */
final class TriageRules
{
    private const APPROVAL = '(?:approv(?:e|ed|es|ing|al)|looks? (?:great|good|fine|perfect)|happy with|good to go|sign(?:ed|ing)? off)';

    private const CHANGE = '(?:changes?|revis(?:e|ed|ions?)|update|include|edits?|amend(?:ments?)?|reword|rewrite|tweaks?|fix|shorten|remove|replace|correct)';

    private const WORDS = [
        'billing' => 'invoice|payment|paid|billing|receipt|gst|refund',
        'complaint' => 'disappointed|unhappy|complaint|not good enough|terrible|unacceptable|too formal|frustrated',
        'approval' => self::APPROVAL,
        'revision' => self::CHANGE,
        'new_request' => 'can we add|could you write|we need|new article|new page|add two|can you create|request',
    ];

    /** @return array{category: C, confidence: int} */
    public static function classify(string $body, bool $isLead): array
    {
        if ($isLead) {
            return ['category' => C::LeadReply, 'confidence' => 95];
        }

        $text = self::clean($body);
        $signals = self::signals($body);
        $hits = array_keys(array_filter(self::WORDS, fn (string $words) => self::has($text, $words)));
        $about = array_values(array_diff($hits, ['approval', 'revision']));

        return match (true) {
            $signals['questioned'] => ['category' => C::Question, 'confidence' => 60],
            $about === [] && $signals['several'] && in_array('approval', $hits, true) => ['category' => C::ApprovalRevision, 'confidence' => 50],
            $signals['withdrawn'], $signals['negated'] => ['category' => C::Revision, 'confidence' => 40],
            $about === [] && $signals['conditional'] => ['category' => C::ApprovalRevision, 'confidence' => 60],
            count($hits) === 1 => ['category' => C::from($hits[0]), 'confidence' => 75],
            $hits === [] && str_contains($body, '?') => ['category' => C::Question, 'confidence' => 60],
            default => ['category' => $hits === [] ? C::Other : C::from($hits[0]), 'confidence' => 30],
        };
    }

    /**
     * Wording that keeps a message from being a plain approval.
     *
     * @return array{withdrawn: bool, negated: bool, conditional: bool, several: bool, questioned: bool, vague: bool}
     */
    public static function signals(string $body): array
    {
        $text = self::clean($body);
        $words = count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY));
        $approval = self::has($text, self::APPROVAL);
        $negated = self::has($text, '(?:not|never|no longer|cannot|can.?t|isn.?t|aren.?t|haven.?t|hasn.?t|don.?t|doesn.?t|won.?t|didn.?t|unable to)\\b[^.?!,;]{0,30}\\b(?:'.self::APPROVAL.'|happy)')
            || self::has($text, self::APPROVAL.'\b[^.?!,;]{0,15}\b(?:not|never|denied|refused|withheld)');

        return [
            'withdrawn' => self::has($text, '(?:ignore|disregard|withdraw|cancel|revoke|retract|take back|undo)\b[^.?!]{0,40}\b(?:approv\w*|sign.?off)') || self::has($text, 'approval\b[^.?!]{0,15}\b(?:withdrawn|revoked|cancelled|retracted)'),
            'negated' => $negated,
            'conditional' => $approval && (self::has($text, self::CHANGE) || self::has($text, 'but|except|however|although|though|once|if|after|until|unless|provided|providing|subject to|as long as|on condition|when you|when we|pending|apart from|other than|almost|nearly')),
            'several' => self::has($text, 'both|(?:all|two|three|four|some) (?:of )?(?:them|these|those|the )?(?:articles|pieces|pages|posts|blogs)|(?:all|some|one|two) of (?:them|these|those|the)')
                || (bool) preg_match('/\b(?:the|your) (?:first|second|third|fourth|last|latest|other|others|rest)(?=\s+(?:one|articles?|pieces?|pages?|posts?|blogs?)\b|\s*(?:[,.;!?]|$)|\s+(?:and|but)\b)/u', $text),
            'questioned' => (bool) preg_match('/\b'.self::APPROVAL.'\b[^.?!]*\?/u', $text),
            'vague' => ($words <= 10 && self::has($text, '(?:some |a few |a couple of |more |any |minor )?(?:changes|edits|revisions|amendments|tweaks)') && ! self::has($text, '(?:to|in|on|for) (?:the|our|my|your)')) || ($negated && $words <= 8),
        ];
    }

    /** Polite endings and "no changes needed" would otherwise look like a condition. */
    private static function clean(string $body): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', mb_strtolower($body)));

        return preg_replace(['/\blet (?:me|us) know (?:if|when|once)\b[^.?!]*/u', '/\bif (?:you|there) (?:need|have|are|is|has) any[^.?!]*/u', '/\b(?:no|without|zero|don.?t need|not need) (?:any |further |more |other )*(?:changes?|edits?|revisions?|amendments?)\b(?: (?:needed|required|necessary|from (?:me|us)))?/u'], ' ', $text);
    }

    private static function has(string $text, string $words): bool
    {
        return (bool) preg_match('/\b(?:'.$words.')\b/u', $text);
    }
}
