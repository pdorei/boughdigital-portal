import React from 'react';
import { DollarSign } from 'lucide-react';
import Checkbox from '@/components/forms/Checkbox';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import TagInput from '@/components/forms/TagInput';

export const LEVELS = [
    { value: 'entry_level', label: 'Entry' },
    { value: 'intermediate', label: 'Intermediate' },
    { value: 'expert', label: 'Expert' },
];

const PAYMENT_TYPES = [
    { value: 'both', label: 'Fixed price and hourly' },
    { value: 'fixed', label: 'Fixed price only' },
    { value: 'hourly', label: 'Hourly only' },
];

/**
 * The search filters (payment type, budget, rate, experience, countries,
 * focus countries). Used for the global Search settings and for a
 * category's own filters. `errorFor(key)` returns the 422 message for a key.
 */
export default function SearchFiltersFields({ values = {}, onChange, errorFor = () => undefined }) {
    const levels = values.experience_levels || [];

    return (
        <div className="form-stack">
            <div className="field-grid">
                <Select label="Payment type" value={values.payment_type || 'both'} options={PAYMENT_TYPES} onChange={(event) => onChange('payment_type', event.target.value)} error={errorFor('payment_type')} />
                <Input icon={DollarSign} type="number" min="0" label="Minimum fixed budget" value={values.min_fixed_budget ?? ''} placeholder="No minimum" onChange={(event) => onChange('min_fixed_budget', event.target.value === '' ? null : Number(event.target.value))} error={errorFor('min_fixed_budget')} />
                <Input icon={DollarSign} type="number" min="0" label="Minimum hourly rate (top of range)" value={values.min_hourly_rate ?? ''} placeholder="No minimum" onChange={(event) => onChange('min_hourly_rate', event.target.value === '' ? null : Number(event.target.value))} error={errorFor('min_hourly_rate')} />
            </div>
            <fieldset className="checkbox-group">
                <legend>Experience levels (none ticked = any)</legend>
                {LEVELS.map((level) => (
                    <Checkbox
                        key={level.value}
                        checked={levels.includes(level.value)}
                        onChange={(event) => onChange('experience_levels', event.target.checked ? [...levels, level.value] : levels.filter((item) => item !== level.value))}
                    >
                        {level.label}
                    </Checkbox>
                ))}
            </fieldset>
            <div className="field-grid">
                <TagInput
                    label="Client countries"
                    values={values.client_countries || []}
                    onChange={(list) => onChange('client_countries', list)}
                    max={50}
                    hint="Empty means any country. Press Enter after each country, e.g. Australia."
                    error={errorFor('client_countries')}
                />
                <TagInput
                    label="Focus countries"
                    values={values.focus_countries || []}
                    onChange={(list) => onChange('focus_countries', list)}
                    max={50}
                    hint="Always searched, even when not in the client countries."
                    error={errorFor('focus_countries')}
                />
            </div>
            <Checkbox checked={Boolean(values.focus_any_budget)} onChange={(event) => onChange('focus_any_budget', event.target.checked)}>
                Accept any fixed budget from focus countries
            </Checkbox>
            <p className="field-hint">
                Only the fixed-price minimum is relaxed. Those jobs always go to Review (never auto-accepted), flagged &ldquo;Below minimum — focus country&rdquo;, and the fixed bid is left empty for you to set before approving. The hourly floor applies to every country.
            </p>
        </div>
    );
}
