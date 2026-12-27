import React from 'react';
import FormError from '@/components/forms/FormError';

export default function FormField({ label, error, hint = null, children, className = '' }) {
    return (
        <label className={`field-label${className ? ` ${className}` : ''}`}>
            <span>{label}</span>
            {children}
            {hint ? <span className="field-hint">{hint}</span> : null}
            <FormError message={error} />
        </label>
    );
}
