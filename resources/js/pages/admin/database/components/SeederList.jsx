import React from 'react';
import { Play, Sprout } from 'lucide-react';
import Button from '@/components/ui/Button';

export default function SeederList({ seeders, canSeed, busy, onRun }) {
    if (!seeders.length) {
        return <p className="card-pad muted">No seeders found.</p>;
    }

    return (
        <ul className="db-seeders">
            {seeders.map((seeder) => (
                <li key={seeder.class}>
                    <span className="db-seeder-icon" aria-hidden="true"><Sprout size={16} /></span>
                    <span className="db-seeder-text">
                        <strong>{seeder.label}</strong>
                        <code>{seeder.class}</code>
                    </span>
                    <Button
                        variant="secondary"
                        icon={Play}
                        onClick={() => onRun(seeder)}
                        disabled={!canSeed || busy}
                        aria-label={`Run ${seeder.class}`}
                    >
                        Run
                    </Button>
                </li>
            ))}
        </ul>
    );
}
