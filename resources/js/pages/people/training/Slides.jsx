import React, { useEffect, useState } from 'react';
import { Pause, Play } from 'lucide-react';
import Button from '@/components/ui/Button';

const speech = typeof window !== 'undefined' && 'speechSynthesis' in window ? window.speechSynthesis : null;

/**
 * Slides, one at a time. With a spoken text they play as a video: the browser reads each text aloud and
 * moves on. The text is always shown too, for people who cannot listen.
 */
export default function Slides({ slides, narration = [], onSeen }) {
    const [index, setIndex] = useState(0);
    const [playing, setPlaying] = useState(false);
    const spoken = narration.some(Boolean);
    const last = index === slides.length - 1;

    useEffect(() => { onSeen(index + 1); }, [index]);

    useEffect(() => {
        if (!playing || !speech) return undefined;
        let current = true;
        const words = new SpeechSynthesisUtterance(narration[index] || slides[index]);
        words.lang = 'en-AU';
        words.onend = () => {
            if (!current) return;
            if (last) setPlaying(false);
            else setIndex(index + 1);
        };
        words.onerror = () => current && setPlaying(false);
        speech.cancel();
        speech.speak(words);

        return () => {
            current = false;
            speech.cancel();
        };
    }, [playing, index]);

    return (
        <section className="form-stack" aria-label="Slides">
            <p className="training-slide preserve-lines" aria-live="polite">{slides[index]}</p>
            <div className="between-row">
                <Button variant="secondary" disabled={!index} onClick={() => setIndex(index - 1)}>Previous</Button>
                <span className="muted">{index + 1} of {slides.length}</span>
                <Button variant="secondary" disabled={last} onClick={() => setIndex(index + 1)}>Next</Button>
            </div>
            {spoken && speech ? <div><Button icon={playing ? Pause : Play} variant="secondary" onClick={() => setPlaying(!playing)}>{playing ? 'Pause' : 'Play with voice'}</Button></div> : null}
            {spoken && narration[index] ? <p className="muted preserve-lines">{narration[index]}</p> : null}
        </section>
    );
}
