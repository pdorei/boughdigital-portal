import React from 'react';

export default function Breadcrumbs({ section, workspaceName, base, title }) {
    return (
        <nav className="crumbs" aria-label="Breadcrumb">
            <a href={`${base}/dashboard`}>{section === 'admin' ? 'Admin' : workspaceName || 'Workspace'}</a>
            <span aria-hidden="true">/</span>
            <strong aria-current="page" title={title}>{title}</strong>
        </nav>
    );
}
