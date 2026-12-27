import React, { lazy, Suspense, useEffect, useRef, useState } from 'react';
import { ArrowLeft, FileText, RefreshCw, Save, Type } from 'lucide-react';
import { generateForPiece, generatePosts, insertTemplate } from '@/api/delivery';
import PieceResults from '@/components/delivery/PieceResults';
import Input from '@/components/forms/Input';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useCollaboration } from '@/hooks/useCollaboration';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { isRunning, useGeneration } from '@/hooks/useGeneration';
import { useDraft } from '@/hooks/useDraft';
import { useWorkspace } from '@/hooks/useWorkspace';
import BriefPanel from '@/pages/delivery/editor/BriefPanel';
import CommentsPanel from '@/pages/delivery/editor/CommentsPanel';
import HistoryPanel from '@/pages/delivery/editor/HistoryPanel';
import KeywordPanel from '@/pages/delivery/editor/KeywordPanel';
import OutlinePanel from '@/pages/delivery/editor/OutlinePanel';
import PostsPanel from '@/pages/delivery/editor/PostsPanel';
import PromptsPanel from '@/pages/delivery/editor/PromptsPanel';
import ScorePanel from '@/pages/delivery/editor/ScorePanel';
import StageBar from '@/pages/delivery/editor/StageBar';
import Worklist from '@/pages/delivery/editor/Worklist';
import { copyText } from '@/utils/copyText';
import { formatNumber } from '@/utils/formatNumber';
import { countWords } from '@/utils/keywords';

// Loaded with the page that needs it, not with the whole portal.
const TextEditor = lazy(() => import('@/pages/delivery/editor/TextEditor'));

const SAVE_LABELS = { saved: 'All changes saved', dirty: 'Unsaved changes', saving: 'Saving…', error: 'Not saved', conflict: 'Not saved: someone else edited this', offline: 'Reconnecting. Your typing is kept in this tab.', ended: 'Not saved: your access ended' };
const CHECKING = ['submitted', 'ai_check'];
const POLL_MS = 5000;

export default function EditorWorkspace({ piece, setPiece, reload, loadLatest, base }) {
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const textRef = useRef(null);
    const [selection, setSelection] = useState('');
    // Together with others when the collaboration server can be reached, otherwise one person at a time.
    const [together, setTogether] = useState(Boolean(piece.collaboration));
    const [sharedBody, setSharedBody] = useState(piece.body);
    const shared = useCollaboration(workspaceSlug, piece, together, { onChanged: reload, onUnavailable: () => setTogether(false), notify });
    // The first autosave moves a ready brief to Writing, so the steps are loaded again.
    const solo = useDraft(workspaceSlug, piece, piece.can.edit && !together, (saved) => saved.stage !== piece.stage && reload());
    const joining = together && !shared.session;
    const draft = together ? { title: shared.title, body: sharedBody } : solo.draft;
    const { flush, status } = together ? shared : solo;
    const editable = piece.can.edit && !joining && status.state !== 'ended';
    const changeTitle = together ? shared.changeTitle : (title) => solo.change({ title });
    const tabs = ['Brief', ...(piece.posts ? ['Posts'] : []), 'Outline', 'Prompts', 'Keywords', 'Comments', ...(piece.can.score || piece.scores.length || piece.review.points.length || piece.review.missing ? ['Scores'] : []), ...(piece.published_url ? ['Results'] : []), 'History'];
    const [tab, setTab] = useState('Brief');
    const activeTab = tabs.includes(tab) ? tab : 'Brief';
    const words = countWords(draft.body);
    const [low, high] = piece.word_range || [0, Infinity];
    const generation = useGeneration(workspaceSlug, async (run) => {
        await reload();
        notify(run.message, run.status === 'done' ? (run.result?.placed === false ? 'warning' : 'success') : 'error');
        // Everyone who has the piece open gets the new text.
        if (together) shared.announce();
    });

    // The AI check runs in the background; look for its result while it does.
    useEffect(() => {
        if (!CHECKING.includes(piece.stage)) return undefined;
        const timer = window.setInterval(() => document.visibilityState === 'visible' && reload(), POLL_MS);

        return () => window.clearInterval(timer);
    }, [piece.stage]);

    // The server looks at everyone's rights every few seconds; a new step can change them, so it looks at once.
    useEffect(() => {
        if (together) shared.announce();
    }, [piece.stage]);

    // Also picks up what was still being written when the page was opened.
    useEffect(() => piece.generations.filter(isRunning).forEach((run) => generation.follow(run, run.kind)), [piece.generations]);

    /** Saves the text first, so no step is ever taken on an older version. */
    async function act(action, message) {
        if (!(await flush())) {
            notify('Save the text first. The last change could not be saved.', 'error');

            return null;
        }
        const response = await run(action, message);
        if (response?.data?.id === piece.id) setPiece(response.data);
        if (response && together) shared.announce();

        return response;
    }

    async function generate(kind, replace) {
        const response = await act(() => generateForPiece(workspaceSlug, piece.id, kind, replace), `Claude is writing the ${kind}. You can leave this page.`);
        if (response) generation.follow(response.data, kind);
    }

    async function writePosts(url, replace) {
        const response = await act(() => generatePosts(workspaceSlug, piece.id, url, replace), 'Claude is reading the page and writing the posts. You can leave this page.');
        if (response) generation.follow(response.data, 'posts');
    }

    async function insertText() {
        if (await act(() => insertTemplate(workspaceSlug, piece.id), 'The starting text is in the editor.')) reload();
    }

    function find(anchor) {
        if (!textRef.current?.find(anchor)) notify('That text is no longer in the piece.', 'warning');
    }

    const panel = { piece, busy, act, workspaceSlug, notify };

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader
                eyebrow={piece.client.name}
                title={piece.title}
                status={<Badge status={piece.stage}>{piece.stage_label}</Badge>}
                description={[piece.writer ? `Writer: ${piece.writer.name}` : 'No writer yet', piece.due_date ? `Due ${formatDate(piece.due_date)}` : 'No due date'].join(' · ')}
                action={<Button icon={ArrowLeft} variant="secondary" href={`${base}/clients/${piece.client.slug}?tab=content&section=articles`}>All articles</Button>}
            />
            <StageBar {...panel} />
            <div className="editor-grid">
                <Card padded>
                    <div className="form-stack">
                        {['conflict', 'ended'].includes(status.state) ? (
                            <div className="notice notice-error" role="alert">
                                <p>{status.message}</p>
                                <div className="inline-actions">
                                    <Button variant="secondary" onClick={() => copyText(draft.body, notify, 'Your text was copied.')}>Copy my text</Button>
                                    <Button icon={RefreshCw} variant="danger" onClick={status.state === 'ended' ? () => window.location.reload() : loadLatest}>Load the latest version</Button>
                                </div>
                            </div>
                        ) : null}
                        {status.state === 'error' ? <p className="notice notice-error" role="alert">{status.message}</p> : null}
                        {piece.can.edit ? null : <p className="notice notice-info">{piece.stage ? `This piece is read only while it is in "${piece.stage_label}".` : 'This piece is not in delivery yet.'}</p>}
                        <Input icon={Type} label="Title" value={draft.title} maxLength={255} readOnly={!editable} onChange={(event) => changeTitle(event.target.value)} />
                        {piece.has_template && editable && !draft.body.trim() ? <div><Button icon={FileText} variant="secondary" disabled={busy} onClick={insertText}>Use the starting text of this type</Button></div> : null}
                        {shared.people.length ? (
                            <ul className="editor-people" aria-label="Also here">
                                {shared.people.map((person) => <li key={person.key} style={{ '--person': person.color }}>{person.name}</li>)}
                            </ul>
                        ) : null}
                        <Suspense fallback={<p className="muted" role="status">Opening the text…</p>}>
                            <TextEditor key={joining ? 'joining' : together ? 'shared' : 'solo'} ref={textRef} body={draft.body} session={together ? shared.session : null} editable={editable} onChange={(body, typed) => (together ? setSharedBody(body) : typed && solo.change({ body }))} onSelect={setSelection} />
                        </Suspense>
                        <div className="between-row">
                            <span className={words < low || words > high ? 'text-warning' : 'muted'}>
                                {formatNumber(words)} words{piece.word_target ? `. ${words < low ? 'Too short' : words > high ? 'Over the target' : 'On target'}: aim for ${formatNumber(low)} to ${formatNumber(high)}.` : ''}
                            </span>
                            {piece.can.edit || status.state === 'offline' ? <span className="inline-actions"><span className="muted" role="status">{SAVE_LABELS[status.state]}</span><Button icon={Save} variant="secondary" onClick={flush} disabled={!['dirty', 'error'].includes(status.state)}>Save</Button></span> : null}
                        </div>
                    </div>
                </Card>
                <Card>
                    <Tabs tabs={tabs} activeTab={activeTab} onChange={setTab} label="Piece details" />
                    <TabPanel tab={activeTab}>
                        <div className="card-pad">
                            {activeTab === 'Brief' ? <BriefPanel {...panel} generate={generate} running={(kind) => generation.running.some((run) => run.note === kind)} hasText={draft.body.trim() !== ''} onUpdated={setPiece} /> : null}
                            {activeTab === 'Posts' ? <PostsPanel {...panel} body={draft.body} running={generation.running.some((run) => run.note === 'posts')} onGenerate={writePosts} /> : null}
                            {activeTab === 'Outline' ? <OutlinePanel piece={piece} draft={draft} find={find} /> : null}
                            {activeTab === 'Prompts' ? <PromptsPanel {...panel} /> : null}
                            {activeTab === 'Keywords' ? <KeywordPanel piece={piece} draft={draft} /> : null}
                            {activeTab === 'Comments' ? <CommentsPanel {...panel} selection={selection} find={find} /> : null}
                            {activeTab === 'Scores' ? <ScorePanel {...panel} reload={reload} /> : null}
                            {activeTab === 'Results' ? <PieceResults results={piece.results} /> : null}
                            {activeTab === 'History' ? <HistoryPanel {...panel} /> : null}
                        </div>
                    </TabPanel>
                </Card>
            </div>
            <Worklist base={base} currentId={piece.id} />
        </>
    );
}
