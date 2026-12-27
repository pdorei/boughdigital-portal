import { useState } from 'react';
import { tabFromUrl, writeTabToUrl } from '@/utils/tabs';

/** The selected tab, kept in the address so a reload or a link opens the same one. */
export function useUrlTab(tabs, param = 'tab') {
    const [tab, setTab] = useState(() => tabFromUrl(param, tabs, tabs[0]));

    return [tab, (next) => {
        setTab(next);
        writeTabToUrl(param, next);
    }];
}
