import { code128Runs } from '@/lib/code128';

/** A real Code 128 barcode as an inline SVG (black bars on white). */
export default function Barcode128({ value, height = 54 }) {
    const { runs, total } = code128Runs(value);
    let x = 0;
    const rects = [];
    runs.forEach((len, i) => {
        // Runs alternate space/bar, starting with the quiet zone (space).
        if (i % 2 === 1) {
            rects.push(<rect key={i} x={x} y={0} width={len} height={height} fill="#000" />);
        }
        x += len;
    });
    return (
        <svg viewBox={`0 0 ${total} ${height}`} height={height} width={total * 1.6}
            style={{ maxWidth: '100%', background: '#fff' }} role="img" aria-label={String(value ?? '')}>
            {rects}
        </svg>
    );
}
