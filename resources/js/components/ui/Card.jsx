import React from 'react';

/** `flat` is a titled section without its own frame, for use inside another card. */
export default function Card({ title, action = null, children, padded = false, flat = false }) {
    return (
        <section className={flat ? 'card-flat' : 'card'}>
            {title || action ? (
                <div className="card-head">
                    {title ? <h2 className="card-title">{title}</h2> : <span />}
                    {action}
                </div>
            ) : null}
            <div className={padded ? 'card-pad' : ''}>{children}</div>
        </section>
    );
}
