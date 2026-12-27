import React from 'react';
import { getClientSatisfaction } from '@/api/clientProfile';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** The score of a client and the parts it is made of. */
export default function SatisfactionCard({ client }) {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getClientSatisfaction(workspaceSlug, client.id), [client.id]);

    return (
        <Card title="Satisfaction" flat>
            <Resource resource={resource} label="Loading satisfaction">
                {({ score, inputs, missing }) => (
                    <>
                        <p><strong>{score === null ? 'No score yet' : `${score} of 100`}</strong></p>
                        {missing.length ? <p className="muted text-sm">Parts without data do not count: {missing.join(', ')}.</p> : null}
                        <ul className="list">{inputs.map((input) => <li className="list-row" key={input.key}><span><strong>{input.label}</strong><span className="cell-sub">Weight {input.weight}</span></span><span>{input.value === null ? 'No data' : input.value}</span></li>)}</ul>
                    </>
                )}
            </Resource>
        </Card>
    );
}
