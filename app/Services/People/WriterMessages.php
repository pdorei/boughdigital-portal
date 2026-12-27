<?php

namespace App\Services\People;

/**
 * The texts of Bough's writer framework, with its own placeholders. The portal fills in what it knows. What is left
 * between < and > is for the person who sends the message, who may also change every word.
 */
final class WriterMessages
{
    /** kind => [what the button says, subject, text, only an Admin may use it] */
    public const TEXTS = [
        'single_article' => ['Feedback on one piece', 'Feedback on your recent <CLIENT NAME> content', <<<'TEXT'
            Hi <NAME>,

            I’m following up on the recent piece of content you completed for <CLIENT NAME>, specifically the <CONTENT TYPE> titled <CONTENT TITLE>.

            That draft required significant edits before we could send it to the client, so I wanted to connect to ensure we correct these issues in future. The main specific issues we had to address were:

            <ISSUE 1>
            <ISSUE 2>
            <ISSUE 3>

            As our partner, we rely on your work to meet the requisite standards to avoid project delays and deliver a fantastic product and service to the client.

            Please take some time to revisit the client’s brand voice and editorial guidelines, which you can find at <LINK>, and let me know if you have any questions or concerns about your ability to meet these requirements. Likewise, if you feel anything about future briefs is unclear, please do not hesitate to ask for clarification before you start writing.

            I plan to assign you the next <CLIENT NAME> piece as soon as I receive it, and we’ll need to see a significant improvement in that piece.

            I look forward to moving on from these issues and to seeing a great piece of work next time.

            Kind regards,
            <YOUR NAME>
            TEXT, false],
        'score_drop' => ['Average score fell', 'Feedback on your recent work', <<<'TEXT'
            Hi <NAME>,

            I’m following up on your recent work to ensure you have everything you need so you can meet the standards you have historically set while working with us.

            As you know, as part of our quality assurance framework, we continuously assess and grade your work against our internal guidelines. When reviewing your work for the last <TIME PERIOD>, I noticed your average score has dropped from <PREVIOUS SCORE> to <SCORE FOR TIME PERIOD>.

            Since this is a change from your usual consistently high-quality work, I wanted to connect and understand if there’s anything we can do to support you in your work. I will continue to assign your work as normal, although we need to see this trend reverse in your upcoming drafts.

            What do you need from me to help you get back on track?

            Kind regards,
            <YOUR NAME>
            TEXT, false],
        'no_work' => ['Three months without work', 'Checking in from Bough Digital', <<<'TEXT'
            Hi <NAME>,

            I’m conducting our regular review of our freelance writers, and wanted to acknowledge that we haven’t had any projects that match your specific skillset and expertise in a while.

            I also just wanted to check that you’re happy to remain on our systems and for us to keep your details in case the perfect project-fit or opportunity to conduct a trial for a prospective new client lands.

            On that note, please let us know if you gain any new skills or expertise in the meantime, which may broaden the projects we can potentially send you.

            Thanks again for all your great work for us - if you require a reference or a testimonial from us to help you gain projects while your work with us is quiet, please let me know.

            <YOUR NAME>
            TEXT, false],
        'no_improvement' => ['Release: no improvement', 'An update on your freelance partner status', <<<'TEXT'
            Hi <NAME>,

            Following my email on <DATE> and our associated discussions about the quality of your work on the <CLIENT NAME> project, we have unfortunately not seen the improvement we were looking for. Your most recent piece, the <CONTENT TYPE> titled <CONTENT TITLE>, still required heavy editing to fix <ISSUE 1>, <ISSUE 2>, and <ISSUE 3>.

            This isn’t sustainable for our business, so we’ve made the decision to deactivate your account, effective immediately.

            Please submit your final invoice for all completed and approved work, which will be paid as usual at the start of next month.

            We appreciate the contributions you’ve made and wish you the best of luck in your freelance career.

            Kind regards,
            <YOUR NAME>
            TEXT, true],
        'letting_go' => ['Release: not about quality', 'An update on your freelancer partnership with Bough Digital', <<<'TEXT'
            Hi <NAME>,

            Thank you for your contributions to Bough Digital, I genuinely value everything you’ve done for our team and clients.

            As part of a regular strategic review of our operational needs and shifting client requirements, we are making some changes to streamline our team of active freelance writers.

            As such, we’ve made the difficult decision to deactivate your Bough Digital Portal and Slack access, effective <DATE>. This means you will no longer receive projects or requests for expressions of interest from our team.

            Please ensure you submit any outstanding invoices for any completed and approved work by <MONTH END DATE> so we can ensure prompt final payment.

            We know that freelance work relies on strong relationships and, for writers, a steady flow of work, and this is not a decision we have taken lightly. We appreciate the work you’ve done for us.

            All the best in your current and future projects,

            <YOUR NAME>
            TEXT, true],
    ];

    /**
     * @param  array<string, string|int|null>  $values  placeholder => text; without a value the placeholder stays
     * @return array{subject: string, message: string}
     */
    public static function fill(string $kind, array $values): array
    {
        $values = array_filter($values, fn ($value) => filled($value));
        $replace = array_combine(array_map(fn (string $name) => "<$name>", array_keys($values)), array_map('strval', array_values($values)));

        return ['subject' => strtr(self::TEXTS[$kind][1], $replace), 'message' => strtr(self::TEXTS[$kind][2], $replace)];
    }

    /** Something a person still has to fill in, or null. */
    public static function open(string $text): ?string
    {
        return preg_match('/<[A-Z][A-Z0-9 ]+>/', $text, $match) ? $match[0] : null;
    }
}
