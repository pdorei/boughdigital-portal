import React, { useState } from 'react';
import { Coffee, Save } from 'lucide-react';
import { saveOwnPreferences } from '@/api/people';
import Input from '@/components/forms/Input';
import Button from '@/components/ui/Button';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useWorkspace } from '@/hooks/useWorkspace';

const SCALE = [{ value: '', label: '—' }, ...Array.from({ length: 10 }, (_, index) => ({ value: index + 1, label: String(index + 1) }))];

export default function WriterPreferences({ profile, onSaved }) {
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, run } = useAction();
    const [ratings, setRatings] = useState(profile.preferences);
    const [drink, setDrink] = useState(profile.favourite_drink || '');

    async function submit(event) {
        event.preventDefault();
        const response = await run(() => saveOwnPreferences(workspaceSlug, { ratings, favourite_drink: drink || null }), 'Preferences saved.');
        if (response) onSaved(response.data);
    }

    return (
        <form className="page-stack" onSubmit={submit}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <p className="muted">Rate each one from 1 (avoid) to 10 (love it). Leave it empty if you have no view. Team Leaders use this to match you to pieces.</p>
            {Object.entries(profile.questions).map(([group, items]) => (
                <fieldset className="rating-group" key={group}>
                    <legend className="card-title">{group}</legend>
                    <div className="rating-grid">
                        {items.map((item) => {
                            const key = `${group}|${item}`;

                            return (
                                <label key={key}>
                                    <span>{item}</span>
                                    <select className="inline-select" value={ratings[key] ?? ''} onChange={(event) => setRatings({ ...ratings, [key]: event.target.value ? Number(event.target.value) : null })}>
                                        {SCALE.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                                    </select>
                                </label>
                            );
                        })}
                    </div>
                </fieldset>
            ))}
            <Input icon={Coffee} label="Favourite drink" value={drink} maxLength={120} onChange={(event) => setDrink(event.target.value)} />
            <div><Button type="submit" icon={Save} loading={busy}>Save preferences</Button></div>
        </form>
    );
}
