export function statusTone(status) {
    if (['active', 'completed', 'published', 'ready', 'connected', 'approved', 'scheduled', 'accepted', 'sent', 'proposal_sent', 'won', 'paid', 'matched', 'granted', 'delivered', 'done', 'live', 'proposal_ready', 'verified'].includes(status)) {
        return 'success';
    }

    if (['on_hold', 'backlog', 'draft', 'paused', 'high', 'urgent', 'error', 'rate_limited', 'failed', 'partial', 'submission_unknown', 'overdue', 'due_soon', 'held', 'check', 'queried', 'blocked', 'revisions', 'needs_review', 'requested', 'dry_run', 'simulated', 'complaint'].includes(status)) {
        return 'warning';
    }

    if (['next_up', 'in_progress', 'assigned', 'writing', 'review', 'running', 'submitting', 'queued', 'platform', 'waiting', 'owner_review', 'open', 'pending', 'issued', 'opened', 'replied', 'meeting', 'submitted', 'ai_check', 'tl_edit', 'client_review', 'brief_ready', 'planned'].includes(status)) {
        return 'info';
    }

    return 'default';
}
