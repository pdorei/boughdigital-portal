import React from 'react';
import PageHeader from '@/components/layout/PageHeader';
import UpworkAutomationForm from '@/pages/admin/upwork/components/UpworkAutomationForm';
import ModeNotice from '@/pages/admin/upwork/components/ModeNotice';

export default function UpworkAutomation() {
    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Upwork"
                title="Search settings"
                description="Search filters, fit rules, bidding and Connects, and the prompts Claude uses. Keywords are set per category; the Upwork and Claude accounts are connected in Connections."
            />
            <ModeNotice />
            <UpworkAutomationForm />
        </div>
    );
}
