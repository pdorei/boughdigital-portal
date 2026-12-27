import React, { useCallback, useEffect, useRef, useState } from 'react';
import { RefreshCw, Search } from 'lucide-react';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import Checkbox from '@/components/forms/Checkbox';
import Select from '@/components/forms/Select';
import { getUpworkCheck, previewUpworkCheck, startUpworkCheck } from '@/api/upwork';
import { refreshNavBadges } from '@/hooks/useNavBadges';

const POLL_MS = 3000;

function plural(count, word) {
    if (count === 1) return `${count} ${word}`;

    return `${count} ${word}${/(s|sh|ch|x)$/.test(word) ? 'es' : 's'}`;
}

function CheckStatus({ check }) {
    if (!check) return null;

    if (check.worker_stalled) {
        return (
            <div className="notice notice-error" role="alert">
                The background worker isn&apos;t running — check the cron job. The check is still waiting; the cron entry that runs the scheduler is described in <code>docs/deployment.md</code>.
            </div>
        );
    }

    if (check.status === 'queued') {
        return <div className="notice notice-info" role="status">Queued… ({check.scope}). Waiting for the background worker.</div>;
    }

    if (check.status === 'running') {
        return <div className="notice notice-info" role="status">Checking… ({check.scope})</div>;
    }

    const tone = check.status === 'completed' ? 'success' : 'warning';
    const compare = check.compare_result;

    return (
        <div className={`notice notice-${tone}`} role="status">
            <strong>Done{check.status !== 'completed' ? ` (${check.status.replace('_', ' ')})` : ''}:</strong>{' '}
            {`${check.found} found, ${check.new} new, ${check.skipped} skipped, ${plural(check.calls_used, 'call')} used.`}
            {check.result ? <span className="cell-sub">{check.result}</span> : null}
            {compare ? (
                <span className="check-compare">
                    {` Compare: combined ${compare.combined}, per keyword ${compare.per_keyword}, in both ${compare.overlap}, only combined ${compare.only_combined}, only per keyword ${compare.only_per_keyword}.`}
                </span>
            ) : null}
            {check.errors?.length ? <ul className="flag-list">{check.errors.slice(0, 3).map((error) => <li key={error}>{error}</li>)}</ul> : null}
        </div>
    );
}

/**
 * "Check for new jobs" button, dialog and live status. The server decides
 * whether a check may start; the dialog shows the estimate and the reason.
 */
export default function CheckForJobs({ onFinished }) {
    const [open, setOpen] = useState(false);
    const [scope, setScope] = useState('');
    const [compare, setCompare] = useState(false);
    const [preview, setPreview] = useState(null);
    const [loading, setLoading] = useState(false);
    const [starting, setStarting] = useState(false);
    const [error, setError] = useState(null);
    const [check, setCheck] = useState(null);
    // The "all categories" preview, used to disable the button with its reason.
    const [ready, setReady] = useState(null);
    const timer = useRef(null);
    const finishedRef = useRef(onFinished);
    finishedRef.current = onFinished;

    const loadPreview = useCallback(async (categoryId, withCompare) => {
        setLoading(true);
        setError(null);
        try {
            const response = await previewUpworkCheck({ categoryId: categoryId || null, compare: withCompare });
            setPreview(response.data);

            return response.data;
        } catch (apiError) {
            setError(apiError.message);

            return null;
        } finally {
            setLoading(false);
        }
    }, []);

    const refreshReady = useCallback(() => previewUpworkCheck().then((response) => {
        setReady(response.data);

        return response.data;
    }), []);

    const poll = useCallback((id) => {
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(async () => {
            try {
                const response = await getUpworkCheck(id);
                setCheck(response.data);

                if (response.data.finished) {
                    refreshNavBadges();
                    refreshReady();
                    finishedRef.current?.(response.data);
                } else {
                    poll(id);
                }
            } catch {
                poll(id);
            }
        }, POLL_MS);
    }, [refreshReady]);

    // Pick up a check that is already queued or running (e.g. after a reload).
    useEffect(() => {
        refreshReady().then((data) => {
            if (data.active_run) {
                setCheck(data.active_run);
                poll(data.active_run.id);
            }
        }).catch(() => {});

        return () => window.clearTimeout(timer.current);
    }, [poll, refreshReady]);

    function openDialog() {
        setOpen(true);
        setScope('');
        setCompare(false);
        loadPreview('', false);
    }

    function changeScope(value) {
        setScope(value);
        const withCompare = value ? compare : false;
        setCompare(withCompare);
        loadPreview(value, withCompare);
    }

    function changeCompare(value) {
        setCompare(value);
        loadPreview(scope, value);
    }

    async function start() {
        setStarting(true);
        setError(null);
        try {
            const response = await startUpworkCheck({ categoryId: scope ? Number(scope) : null, compare });
            setCheck(response.data);
            setOpen(false);
            poll(response.data.id);
        } catch (apiError) {
            setError(apiError.errors?.check?.[0] || apiError.message);
            loadPreview(scope, compare);
        } finally {
            setStarting(false);
        }
    }

    const running = check && !check.finished;
    // Not enough calls for every category may still leave room for one, so
    // that reason does not disable the button; the dialog shows it instead.
    const budgetOnly = ready && ready.estimate?.total > ready.calls_left_today && ready.calls_left_today > 0;
    const buttonBlocked = !running && ready?.blocked_reason && !budgetOnly ? ready.blocked_reason : null;
    const categories = preview?.categories || [];
    const scopeOptions = [
        { value: '', label: 'All enabled categories' },
        ...(preview?.all_categories || categories).map((category) => ({ value: String(category.id), label: category.name })),
    ];
    const blocked = preview?.blocked_reason;

    return (
        <>
            <span className="check-action">
                <Button icon={running ? RefreshCw : Search} onClick={openDialog} disabled={Boolean(running || buttonBlocked)} title={buttonBlocked || undefined} aria-describedby={buttonBlocked ? 'check-blocked-reason' : undefined}>
                    {running ? 'Checking…' : 'Check for new jobs'}
                </Button>
                {buttonBlocked ? <span id="check-blocked-reason" className="field-hint">{buttonBlocked}</span> : null}
            </span>
            {check ? <div className="check-status"><CheckStatus check={check} /></div> : null}
            {open ? (
                <Modal
                    title="Check Upwork for new jobs"
                    description="Searches Upwork once now. Scoring and proposal drafts for new jobs follow in the background."
                    onClose={() => { setOpen(false); refreshReady().catch(() => {}); }}
                    busy={starting}
                    footer={(
                        <>
                            <Button variant="secondary" onClick={() => setOpen(false)} disabled={starting}>Cancel</Button>
                            <Button icon={Search} onClick={start} disabled={starting || loading || !preview || Boolean(blocked)}>
                                {starting ? 'Starting…' : 'Check now'}
                            </Button>
                        </>
                    )}
                >
                    <div className="form-stack">
                        {error ? <div className="notice notice-error" role="alert">{error}</div> : null}
                        <Select label="What to check" value={scope} options={scopeOptions} onChange={(event) => changeScope(event.target.value)} disabled={loading && !preview} />
                        {scope ? (
                            <Checkbox checked={compare} onChange={(event) => changeCompare(event.target.checked)}>
                                Compare search modes (uses extra calls)
                            </Checkbox>
                        ) : null}
                        {compare ? <p className="field-hint">Searches this category both ways (one combined search and one per keyword) and shows how many jobs each found, so you can decide whether to switch on combined search.</p> : null}
                        {preview ? (
                            <dl className="job-facts">
                                <div><dt>Estimated Upwork API calls</dt><dd>{`About ${preview.estimate.total} (${plural(preview.estimate.searches, 'search')} + about ${preview.estimate.details} job details)`}</dd></div>
                                <div><dt>Calls left today for searches</dt><dd>{preview.calls_left_today}</dd></div>
                            </dl>
                        ) : null}
                        {loading ? <p className="field-hint">Working out the estimate…</p> : null}
                        {blocked ? <div className="notice notice-warning" role="status">{blocked}</div> : null}
                    </div>
                </Modal>
            ) : null}
        </>
    );
}
