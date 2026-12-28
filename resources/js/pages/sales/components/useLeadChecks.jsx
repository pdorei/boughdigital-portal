import React, { useEffect, useRef, useState } from 'react';
import { ShieldCheck } from 'lucide-react';
import Button from '@/components/ui/Button';

/** The form is usually submitted from the bottom; bring the message into view. */
function Notice({ children }) {
    const ref = useRef(null);
    useEffect(() => {
        // Not returned: newer browsers answer with a promise, which React would call as the clean-up.
        ref.current?.scrollIntoView({ block: 'center' });
    }, []);

    return <div className="notice notice-warning" role="status" ref={ref}>{children}</div>;
}

/**
 * What stopped a lead form. `guard` runs the save and remembers the answer, `notice` goes above the fields and
 * `reason` is the extra field an Admin gets when they may decide.
 */
export function useLeadChecks(onOpenLead = null) {
    const [checks, setChecks] = useState([]);
    const existing = [...new Map(checks.filter((check) => check.lead).map((check) => [check.lead.id, check.lead])).values()];
    const mayDecide = checks.length > 0 && checks.every((check) => check.can_override);

    async function guard(save) {
        setChecks([]);
        try {
            return await save();
        } catch (error) {
            setChecks(error.payload?.checks || []);
            throw error;
        }
    }

    return {
        guard,
        reset: () => setChecks([]),
        reason: mayDecide && { name: 'override_reason', label: 'Reason to add it anyway', icon: ShieldCheck, value: '', required: true, minLength: 5, maxLength: 300, hint: 'Kept with the lead, with your name.' },
        notice: checks.length ? (
            <Notice>
                <ul className="plain-list">{checks.map((check) => <li key={check.code}>{check.message}</li>)}</ul>
                {existing.map((lead) => (
                    <div className="between-row" key={lead.id}>
                        <span><strong>{lead.company}</strong><span className="cell-sub">{[lead.website, lead.status_label, lead.owner || 'Unassigned'].filter(Boolean).join(' · ')}</span></span>
                        {onOpenLead ? <Button variant="secondary" onClick={() => onOpenLead(lead.id)}>Open this lead</Button> : null}
                    </div>
                ))}
            </Notice>
        ) : null,
    };
}
