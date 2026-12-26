import React from 'react';
import { Building2, ExternalLink } from 'lucide-react';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import { useWorkspace } from '@/hooks/useWorkspace';
import MinimalLayout from '@/layouts/MinimalLayout';

export default function ClientDirectory() {
    const { pageData } = useWorkspace();

    return (
        <MinimalLayout title="Client directory">
            <Card>
                {pageData.clients.length ? (
                    <ul className="list">
                        {pageData.clients.map(({ name, website_url }, index) => (
                            <li className="list-row flex-wrap gap-2" key={index}>
                                <strong className="break-words">{name}</strong>
                                {website_url ? (
                                    <a className="client-link inline-flex min-w-0 items-center gap-2" href={website_url} target="_blank" rel="noopener noreferrer">
                                        <span className="break-all">{website_url}</span><ExternalLink size={15} aria-hidden="true" />
                                    </a>
                                ) : <span className="muted">No website listed</span>}
                            </li>
                        ))}
                    </ul>
                ) : <EmptyState icon={Building2} title="No clients shared yet" copy="Your workspace administrator can give you access." />}
            </Card>
        </MinimalLayout>
    );
}
