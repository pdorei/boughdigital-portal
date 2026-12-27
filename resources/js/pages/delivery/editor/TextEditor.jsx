import React, { useEffect, useImperativeHandle, useState } from 'react';
import { EditorContent, Extension, useEditor, useEditorState } from '@tiptap/react';
import Collaboration from '@tiptap/extension-collaboration';
import CollaborationCaret from '@tiptap/extension-collaboration-caret';
import { Bold, Heading2, Heading3, Italic, Link2, List, ListOrdered, Redo2, Undo2 } from 'lucide-react';
import { Plugin } from '@tiptap/pm/state';
import { Slice } from '@tiptap/pm/model';
import Input from '@/components/forms/Input';
import Button from '@/components/ui/Button';
import { toDoc, toText } from '@/editor/format';
import { baseExtensions } from '@/editor/schema';

/** Pasted plain text keeps its lines, headings and lists. */
const PlainPaste = Extension.create({
    name: 'plainPaste',
    addProseMirrorPlugins() {
        return [new Plugin({ props: { clipboardTextParser: (text, context, plain, view) => Slice.maxOpen(view.state.schema.nodeFromJSON(toDoc(text)).content) } })];
    },
});

const TOOLS = [
    { label: 'Heading', icon: Heading2, active: ['heading', { level: 2 }], run: (chain) => chain.toggleHeading({ level: 2 }) },
    { label: 'Subheading', icon: Heading3, active: ['heading', { level: 3 }], run: (chain) => chain.toggleHeading({ level: 3 }) },
    { label: 'Bold', icon: Bold, active: ['bold'], run: (chain) => chain.toggleBold() },
    { label: 'Italic', icon: Italic, active: ['italic'], run: (chain) => chain.toggleItalic() },
    { label: 'Bulleted list', icon: List, active: ['bulletList'], run: (chain) => chain.toggleBulletList() },
    { label: 'Numbered list', icon: ListOrdered, active: ['orderedList'], run: (chain) => chain.toggleOrderedList() },
];

function Toolbar({ editor }) {
    const [link, setLink] = useState(null);
    const active = useEditorState({ editor, selector: ({ editor: current }) => ({ ...Object.fromEntries(TOOLS.map((tool) => [tool.label, current.isActive(...tool.active)])), link: current.isActive('link'), undo: current.can().undo(), redo: current.can().redo() }) });
    const tool = (label, Icon, onClick, pressed, disabled = false) => <button key={label} type="button" className="editor-tool" aria-label={label} title={label} aria-pressed={pressed} disabled={disabled} onMouseDown={(event) => event.preventDefault()} onClick={onClick}><Icon size={17} aria-hidden="true" /></button>;

    function saveLink(event) {
        event.preventDefault();
        const typed = link.trim();
        const href = !typed || /^(https?:\/\/|mailto:)/i.test(typed) ? typed : `https://${typed}`;
        const chain = editor.chain().focus().extendMarkRange('link');
        (href ? chain.setLink({ href }) : chain.unsetLink()).run();
        setLink(null);
    }

    return (
        <>
            <div className="editor-toolbar" role="toolbar" aria-label="Formatting">
                {TOOLS.map(({ label, icon, run }) => tool(label, icon, () => run(editor.chain().focus()).run(), active[label]))}
                {tool('Link', Link2, () => setLink(link === null ? editor.getAttributes('link').href || '' : null), active.link || link !== null)}
                <span className="editor-tool-gap" />
                {tool('Undo', Undo2, () => editor.chain().focus().undo().run(), undefined, !active.undo)}
                {tool('Redo', Redo2, () => editor.chain().focus().redo().run(), undefined, !active.redo)}
            </div>
            {link !== null ? (
                <form className="editor-link" onSubmit={saveLink}>
                    <Input icon={Link2} label="Link address" value={link} placeholder="https://" onChange={(event) => setLink(event.target.value)} autoFocus />
                    <Button type="submit" variant="secondary">{link.trim() ? 'Set link' : 'Remove link'}</Button>
                </form>
            ) : null}
        </>
    );
}

/** The words of the document with the place of each character, so a quoted passage can be found again. */
function findText(doc, wanted) {
    let text = '';
    const places = [];
    doc.descendants((node, position) => {
        if (node.isTextblock && text) {
            text += '\n';
            places.push(position);
        }
        if (node.isText) {
            for (let index = 0; index < node.text.length; index += 1) places.push(position + index);
            text += node.text;
        }
    });
    const start = text.indexOf(wanted);

    return start < 0 ? null : { from: places[start], to: places[start + wanted.length - 1] + 1 };
}

/** The text of a piece. With a session it is shared with everyone who has it open; without one it edits `body`. */
export default function TextEditor({ body, session, editable, onChange, onSelect, ref }) {
    const editor = useEditor({
        editable,
        extensions: [
            ...baseExtensions({ history: !session }), PlainPaste,
            ...(session ? [Collaboration.configure({ document: session.document }), CollaborationCaret.configure({ provider: session.provider })] : []),
        ],
        ...(session ? {} : { content: toDoc(body) }),
        editorProps: { attributes: { role: 'textbox', 'aria-multiline': 'true', 'aria-label': 'Text', class: 'piece-text', spellcheck: 'true' } },
        onCreate: ({ editor: current }) => session && onChange(toText(current.getJSON()), false),
        onUpdate: ({ editor: current }) => onChange(toText(current.getJSON()), true),
        onSelectionUpdate: ({ editor: current }) => onSelect(current.state.doc.textBetween(current.state.selection.from, current.state.selection.to, '\n').trim()),
    }, [session]);

    useEffect(() => {
        editor?.setEditable(editable, false);
    }, [editor, editable]);

    // Text loaded again by the page. What is being typed here already equals it.
    useEffect(() => {
        if (editor && !session && toText(editor.getJSON()) !== body) editor.commands.setContent(toDoc(body), { emitUpdate: false });
    }, [editor, body, session]);

    useImperativeHandle(ref, () => ({
        find: (wanted) => {
            const found = editor && findText(editor.state.doc, wanted);
            if (!found) return false;
            editor.chain().focus(null, { scrollIntoView: false }).setTextSelection(found).scrollIntoView().run();

            return true;
        },
    }), [editor]);

    return (
        <div className={`editor-text${editable ? '' : ' is-read-only'}`}>
            {editor && editable ? <Toolbar editor={editor} /> : null}
            <EditorContent editor={editor} />
        </div>
    );
}
