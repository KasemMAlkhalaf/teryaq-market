'use client';

import { useId, useState } from 'react';

export interface Point {
  /** ISO date (YYYY-MM-DD) or any label. */
  label: string;
  value: number;
}

/**
 * One series over time as columns (dashboards: sales or orders per day).
 * Follows the dataviz rules: one hue (brand primary, validated), one axis,
 * thin columns (<= 24px) with a 4px rounded top and a square base, a 2px
 * gap between neighbours, hairline grid, a hover/focus tooltip, values in
 * text colour, and the same data as a table for screen readers. A single
 * series has no legend: the title names it.
 */
export function ColumnChart({ title, points, format, axisFormat, height = 180 }: {
  title: string;
  points: Point[];
  format: (v: number) => string;
  axisFormat?: (v: number) => string;
  height?: number;
}) {
  const id = useId();
  const [active, setActive] = useState<number | null>(null);
  const width = 640;
  const pad = { top: 12, bottom: 22, start: 48, end: 8 };
  const plotW = width - pad.start - pad.end;
  const plotH = height - pad.top - pad.bottom;
  const max = Math.max(1, ...points.map((p) => p.value));
  const ticks = niceTicks(max);
  const top = ticks[ticks.length - 1] ?? max;
  const slot = plotW / Math.max(1, points.length);
  const barW = Math.max(2, Math.min(24, slot - 2));
  const y = (v: number) => pad.top + plotH - (v / top) * plotH;
  const fmtAxis = axisFormat ?? format;
  const labelEvery = Math.ceil(points.length / 7);

  return (
    <figure className="relative">
      <figcaption className="mb-2 text-sm font-bold">{title}</figcaption>
      <svg viewBox={`0 0 ${width} ${height}`} className="w-full" role="img" aria-labelledby={`${id}-t`} style={{ direction: 'ltr' }}>
        <title id={`${id}-t`}>{title}</title>
        {ticks.map((t) => (
          <g key={t}>
            <line x1={pad.start} x2={width - pad.end} y1={y(t)} y2={y(t)} stroke="var(--color-border)" strokeWidth={1} />
            <text x={pad.start - 6} y={y(t) + 4} textAnchor="end" fontSize={11} fill="var(--color-text-muted)">{fmtAxis(t)}</text>
          </g>
        ))}
        {points.map((p, i) => {
          const x = pad.start + i * slot + (slot - barW) / 2;
          const h = Math.max(p.value > 0 ? 2 : 0, (p.value / top) * plotH);
          const r = Math.min(4, barW / 2, h);
          const base = pad.top + plotH;
          return (
            <g key={p.label}>
              {/* Rounded top, square base. */}
              {h > 0 && (
                <path
                  d={`M${x},${base} V${base - h + r} Q${x},${base - h} ${x + r},${base - h} H${x + barW - r} Q${x + barW},${base - h} ${x + barW},${base - h + r} V${base} Z`}
                  fill="var(--color-primary)"
                  opacity={active === null || active === i ? 1 : 0.45}
                />
              )}
              {/* Hit target: the whole slot, taller than the mark. */}
              <rect
                x={pad.start + i * slot}
                y={pad.top}
                width={slot}
                height={plotH}
                fill="transparent"
                tabIndex={0}
                aria-label={`${shortDate(p.label)}: ${format(p.value)}`}
                onMouseEnter={() => setActive(i)}
                onMouseLeave={() => setActive(null)}
                onFocus={() => setActive(i)}
                onBlur={() => setActive(null)}
              />
              {i % labelEvery === 0 && (
                <text x={x + barW / 2} y={height - 6} textAnchor="middle" fontSize={11} fill="var(--color-text-muted)">{shortDate(p.label)}</text>
              )}
            </g>
          );
        })}
        <line x1={pad.start} x2={width - pad.end} y1={pad.top + plotH} y2={pad.top + plotH} stroke="var(--color-border)" strokeWidth={1} />
      </svg>
      {active !== null && points[active] && (
        <div
          role="status"
          className="pointer-events-none absolute top-6 rounded-lg border border-line bg-surface px-3 py-1.5 text-sm shadow"
          style={{ left: `clamp(0px, calc(${((pad.start + active * slot + slot / 2) / width) * 100}% - 60px), calc(100% - 140px))` }}
        >
          <div className="text-xs text-muted">{shortDate(points[active].label)}</div>
          <div className="font-bold">{format(points[active].value)}</div>
        </div>
      )}
      <table className="sr-only">
        <caption>{title}</caption>
        <tbody>
          {points.map((p) => (
            <tr key={p.label}><th scope="row">{p.label}</th><td>{format(p.value)}</td></tr>
          ))}
        </tbody>
      </table>
    </figure>
  );
}

/** 2026-11-16 → 16/11 */
function shortDate(label: string): string {
  const m = /^\d{4}-(\d{2})-(\d{2})$/.exec(label);
  return m ? `${Number(m[2])}/${Number(m[1])}` : label;
}

/** 0 and up to 3 round steps covering [max]. */
function niceTicks(max: number): number[] {
  const rough = max / 3;
  const pow = 10 ** Math.floor(Math.log10(rough));
  const step = ([1, 2, 2.5, 5, 10].map((m) => m * pow).find((s) => s >= rough)) ?? pow * 10;
  return [0, step, step * 2, step * 3].filter((t, i) => i === 0 || t - step < max);
}
