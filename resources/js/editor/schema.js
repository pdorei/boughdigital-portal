import StarterKit from '@tiptap/starter-kit';

/** What a piece may contain: exactly what format.js can store. The collaboration server uses the same list. */
export function baseExtensions({ history = true } = {}) {
    return [StarterKit.configure({
        heading: { levels: [1, 2, 3] },
        link: { openOnClick: false, protocols: ['mailto'], HTMLAttributes: { rel: 'noopener noreferrer nofollow', target: '_blank' } },
        blockquote: false,
        code: false,
        codeBlock: false,
        hardBreak: false,
        horizontalRule: false,
        strike: false,
        underline: false,
        trailingNode: false,
        ...(history ? {} : { undoRedo: false }),
    })];
}
