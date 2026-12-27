import React from 'react';
import { SlidersHorizontal } from 'lucide-react';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import StatsGrid from '@/components/ui/StatsGrid';
import PageHeader from '@/components/layout/PageHeader';
import { useWorkspace } from '@/hooks/useWorkspace';
import { platformStats } from '@/pages/admin/components/platformStats';
import QueuePanel from '@/pages/admin/system/QueuePanel';

export default function AdminSystem() {
    const { pageData } = useWorkspace();

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Super Admin"
                title="System"
                description="Platform health at a glance."
            />
            <StatsGrid stats={platformStats(pageData.stats || [])} />
            <QueuePanel />
            <Card title="Configuration">
                <div className="card-pad between-row">
                    <p className="section-copy">File storage, service connections and the Upwork automation are configured in Settings.</p>
                    <Button variant="secondary" icon={SlidersHorizontal} href="/admin/settings">Open settings</Button>
                </div>
            </Card>
        </div>
    );
}
