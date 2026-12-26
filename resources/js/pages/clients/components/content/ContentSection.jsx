import { usePermissions } from '@/hooks/usePermissions';
import React, { useState } from 'react';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import ArticleManager from '@/pages/clients/components/content/articles/ArticleManager';
import CalendarManager from '@/pages/clients/components/content/calendar/CalendarManager';
import PillarManager from '@/pages/clients/components/content/pillars/PillarManager';
import { tabFromUrl, writeTabToUrl } from '@/utils/tabs';

const SECTIONS = ['Calendar', 'Pillars', 'Articles'];

/**
 * Editorial planning and the article library. Separate from Documents, which
 * holds files and reference material.
 */
export default function ContentSection({ client, base, writers, canCreateArticle }) {
    const { can: allowed } = usePermissions();
    const sections = SECTIONS.filter(name => allowed('delivery.' + name.toLowerCase() + '.view'));
    const [section, setSection] = useState(() => tabFromUrl('section', sections, sections[0]));

    function change(next) {
        setSection(next);
        writeTabToUrl('section', next);
    }

    return (
        <div className="form-stack">
            <Tabs tabs={sections} activeTab={section} onChange={change} label="Content sections" />
            <TabPanel tab={section}>
                {section === 'Calendar' ? <CalendarManager client={client} base={base} writers={writers} canCreateArticle={canCreateArticle} /> : null}
                {section === 'Pillars' ? <PillarManager client={client} /> : null}
                {section === 'Articles' ? <ArticleManager client={client} base={base} writers={writers} /> : null}
            </TabPanel>
        </div>
    );
}
