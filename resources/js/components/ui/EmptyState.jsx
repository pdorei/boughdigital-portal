import React from 'react';
import { Sparkles } from 'lucide-react';

export default function EmptyState({ icon: Icon = Sparkles, title, copy }) {
    return (
        <div className="empty">
            <div>
                <span className="empty-icon" aria-hidden="true"><Icon size={22} /></span>
                <h3>{title}</h3>
                {copy ? <p>{copy}</p> : null}
            </div>
        </div>
    );
}
