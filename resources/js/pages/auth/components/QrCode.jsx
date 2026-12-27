import React, { useMemo } from 'react';
import qrcode from 'qrcode-generator';

const QUIET = 4;

/** Drawn in the browser, so the text inside it goes nowhere else. */
export default function QrCode({ text, label }) {
    const { path, size } = useMemo(() => {
        const code = qrcode(0, 'M');
        code.addData(text);
        code.make();
        const count = code.getModuleCount();
        let d = '';
        for (let row = 0; row < count; row += 1) {
            for (let column = 0; column < count; column += 1) {
                if (code.isDark(row, column)) d += `M${column + QUIET} ${row + QUIET}h1v1h-1z`;
            }
        }

        return { path: d, size: count + QUIET * 2 };
    }, [text]);

    return (
        <svg className="qr-code" viewBox={`0 0 ${size} ${size}`} role="img" aria-label={label} shapeRendering="crispEdges">
            <rect width={size} height={size} fill="#fff" />
            <path d={path} fill="#000" />
        </svg>
    );
}
