import React from 'react';
import { Terminal } from 'lucide-react';

/**
 * The command that ran and its output, like Pickleball's console panel.
 */
export default function ConsoleOutput({ console: result }) {
    if (!result) {
        return null;
    }

    return (
        <section className="db-console" aria-label="Command output">
            <div className="db-console-head">
                <p className="db-console-command">
                    <Terminal size={15} aria-hidden="true" />
                    <span>{result.command}</span>
                </p>
                <span className={`db-console-badge ${result.succeeded ? 'is-ok' : 'is-failed'}`}>{result.succeeded ? 'Done' : 'Failed'}</span>
            </div>
            <pre className="db-console-output">{result.output}</pre>
        </section>
    );
}
