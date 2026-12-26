import React, { useEffect, useRef } from 'react';
import { AlertCircle } from 'lucide-react';

export default function ErrorState({ title = 'Something went wrong', copy = 'Please try again.' }) {
    const ref = useRef(null);

    // A long form is usually submitted from the bottom; bring the message into view.
    useEffect(() => {
        ref.current?.scrollIntoView({ block: 'nearest' });
    }, [title, copy]);

    return (
        <div ref={ref} className="error-state" role="alert">
            <AlertCircle size={20} aria-hidden="true" />
            <div>
                <strong>{title}</strong>
                <p>{copy}</p>
            </div>
        </div>
    );
}
