import React from 'react';

/**
 * `loading` disables the button and shows a spinner over the label. The label
 * stays in place (hidden) so the button keeps its width and nothing jumps.
 */
export default function Button({ children, icon: Icon, variant = 'primary', full = false, type = 'button', href = null, className = '', loading = false, disabled, ...props }) {
    const classes = `btn btn-${variant}${full ? ' btn-full' : ''}${loading ? ' is-loading' : ''}${className ? ` ${className}` : ''}`;
    const content = (
        <>
            <span className="btn-label">
                {Icon ? <Icon size={17} /> : null}
                {children}
            </span>
            {loading ? <span className="btn-spinner" aria-hidden="true" /> : null}
        </>
    );

    if (href) {
        return <a className={classes} href={href} {...props}>{content}</a>;
    }

    return <button className={classes} type={type} disabled={disabled || loading} aria-busy={loading || undefined} {...props}>{content}</button>;
}
