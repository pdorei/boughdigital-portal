import React, { useId } from 'react';
import { ChevronDown } from 'lucide-react';

/**
 * Full-width card whose header stays visible while its content opens and
 * closes. The parent owns `open`, so it can also open the card itself, for
 * example to show a validation error.
 *
 * The content stays mounted while closed: unsaved form values are kept, and
 * it cannot be reached by keyboard or screen reader until it is opened.
 */
export default function CollapsibleCard({ icon: Icon = null, title, description = null, status = null, open, onOpenChange, children }) {
    const contentId = useId();

    return (
        <section className={`card collapsible-card${open ? ' is-open' : ''}`}>
            <div className="collapsible-head">
                {Icon ? <span className="collapsible-icon"><Icon size={18} aria-hidden="true" /></span> : null}
                <h2 className="card-title">{title}</h2>
                {description ? <p className="collapsible-description">{description}</p> : null}
                {status ? <span className="collapsible-status">{status}</span> : null}
                <button type="button" className="btn btn-secondary collapsible-toggle" aria-expanded={open} aria-controls={contentId} onClick={() => onOpenChange(!open)}>
                    <span>{open ? 'Hide' : 'Show'}<span className="sr-only"> {title}</span></span>
                    <ChevronDown className="collapsible-chevron" size={16} aria-hidden="true" />
                </button>
            </div>
            <div id={contentId} className="collapsible-content">
                <div className="collapsible-clip">
                    <div className="collapsible-body">{children}</div>
                </div>
            </div>
        </section>
    );
}
