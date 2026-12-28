import React from 'react';
import FormField from '@/components/forms/FormField';

export default function Select({ name, label, options = [], defaultValue = '', error, disabled = false, required = false, value, onChange, className = '' }) {
    const controlProps = value === undefined ? { defaultValue, onChange } : { value, onChange };

    return (
        <FormField label={label} error={error} className={className}>
            <span className={`field-shell${error ? ' has-error' : ''}`}>
                <select name={name} disabled={disabled} required={required} {...controlProps}>
                    {options.map((option) => <option key={option.value} value={option.value} disabled={option.disabled}>{option.label}</option>)}
                </select>
            </span>
        </FormField>
    );
}
