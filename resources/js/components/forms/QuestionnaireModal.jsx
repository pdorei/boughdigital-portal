import React from 'react';
import FormModal from '@/components/forms/FormModal';

const TICK = 'tones.';

/** The questions of the content immersion document, for staff and for the client. */
export default function QuestionnaireModal({ sections, description, onSave, onClose }) {
    const questions = sections.flatMap((section) => section.questions);
    const tones = questions.find((row) => row.key === 'tones');
    const fields = questions.flatMap((row) => {
        if (row.key === 'tones') return row.options.map((tone) => ({ name: TICK + tone, label: `Tone: ${tone}`, type: 'checkbox', value: row.answer?.includes(tone), half: true }));
        if (row.options) return [{ name: row.key, label: row.question, type: 'select', value: row.answer, options: [{ value: '', label: 'Not answered' }, ...row.options.map((option) => ({ value: option, label: option }))] }];

        return [{ name: row.key, label: row.question, type: 'textarea', rows: 3, value: row.answer }];
    });

    // Only what changed is sent, so an answer someone else gave in the meantime stays.
    const submit = (values) => {
        const given = { ...values, tones: tones.options.filter((tone) => values[TICK + tone]) };
        const text = (value) => (Array.isArray(value) ? value.join('|') : (value || '').replaceAll('\r\n', '\n'));

        return onSave(Object.fromEntries(questions.filter((row) => text(given[row.key]) !== text(row.answer)).map((row) => [row.key, given[row.key]])));
    };

    return <FormModal title="Questions about the business" description={description} wide submitLabel="Save answers" fields={fields} onClose={onClose} onSubmit={submit} />;
}
