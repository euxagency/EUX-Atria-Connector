import { __ } from '@wordpress/i18n';
import { useState, useEffect, useLayoutEffect, useRef } from '@wordpress/element';

import { formatNumber, niceMax, curvePath } from './utils';

const ActivityChart = ({ buckets, unit, categories, selectedKey, onSelect, drawKey }) => {
    const wrapRef = useRef(null);
    const tooltipRef = useRef(null);
    const [width, setWidth] = useState(0);
    const [hover, setHover] = useState(null);

    // Follow the container width.
    useEffect(() => {
        const node = wrapRef.current;
        if (!node) {
            return undefined;
        }
        const update = () => setWidth(node.clientWidth);
        update();

        if (window.ResizeObserver) {
            const observer = new window.ResizeObserver(update);
            observer.observe(node);
            return () => observer.disconnect();
        }
        window.addEventListener('resize', update);
        return () => window.removeEventListener('resize', update);
    }, []);

    const narrow = width < 520;
    const height = narrow ? 220 : 280;
    const pad = { left: narrow ? 38 : 46, right: narrow ? 8 : 16, top: 16, bottom: 30 };
    const plotW = Math.max(1, width - pad.left - pad.right);
    const plotH = height - pad.top - pad.bottom;
    const step = plotW / Math.max(1, buckets.length);

    const points = buckets.map((bucket, index) => ({
        index,
        bucket,
        value: categories.reduce((sum, { key }) => sum + bucket.categories[key].total, 0),
        failed: categories.reduce((sum, { key }) => sum + bucket.categories[key].failed, 0),
    }));

    // The line runs up to today; the days still to come are left empty.
    const past = points.filter((p) => !p.bucket.future);
    const firstFuture = points.find((p) => p.bucket.future);

    const yMax = niceMax(Math.max(0, ...points.map((p) => p.value)) * 1.1);
    const x = (index) => pad.left + (index + 0.5) * step;
    const y = (value) => pad.top + plotH - Math.min(1, value / yMax) * plotH;

    const coords = past.map((p) => [x(p.index), y(p.value)]);
    const line = curvePath(coords);
    const area = coords.length
        ? `${line} L${x(past[past.length - 1].index).toFixed(1)} ${y(0)} L${x(past[0].index).toFixed(1)} ${y(0)} Z`
        : '';

    // As many axis labels as fit without touching.
    const labelStep = Math.max(1, Math.ceil(buckets.length / Math.max(2, Math.floor(plotW / 64))));

    const hovered = null !== hover ? points[hover] : null;
    const selected = points.find((p) => p.bucket.key === selectedKey);

    // Keep the tooltip inside the chart.
    useLayoutEffect(() => {
        const tooltip = tooltipRef.current;
        if (!tooltip || !hovered) {
            return;
        }
        const left = x(hovered.index) - tooltip.offsetWidth / 2;
        const clamped = Math.max(0, Math.min(left, width - tooltip.offsetWidth));
        tooltip.style.transform = `translateX(${Math.round(clamped)}px)`;
    });

    return (
        <div className="atria-connector-chart" ref={wrapRef}>
            {width > 0 && (
                <svg
                    className="atria-connector-svg"
                    viewBox={`0 0 ${width} ${height}`}
                    width={width}
                    height={height}
                    role="img"
                    aria-label={
                        'month' === unit
                            ? __('Events per month', 'atria-connector')
                            : __('Events per day', 'atria-connector')
                    }
                    onMouseLeave={() => setHover(null)}
                >
                    <defs>
                        <linearGradient id="atria-connector-area" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor="#7038e2" stopOpacity="0.26" />
                            <stop offset="100%" stopColor="#7038e2" stopOpacity="0" />
                        </linearGradient>
                    </defs>

                    {[0, yMax / 2, yMax].map((value) => (
                        <g key={value}>
                            <line
                                x1={pad.left}
                                x2={width - pad.right}
                                y1={y(value)}
                                y2={y(value)}
                                className={0 === value ? 'atria-connector-svg-base' : 'atria-connector-svg-grid'}
                            />
                            <text x={pad.left - 10} y={y(value) + 4} textAnchor="end" className="atria-connector-svg-tick">
                                {formatNumber(value)}
                            </text>
                        </g>
                    ))}

                    {firstFuture && (
                        <rect
                            x={pad.left + firstFuture.index * step}
                            y={pad.top}
                            width={(points.length - firstFuture.index) * step}
                            height={plotH}
                            className="atria-connector-svg-future"
                        />
                    )}

                    {buckets.map((bucket, index) =>
                        0 === index % labelStep ? (
                            <text key={bucket.key} x={x(index)} y={height - 8} textAnchor="middle" className="atria-connector-svg-tick">
                                {bucket.label}
                            </text>
                        ) : null
                    )}

                    {hovered && (
                        <line
                            x1={x(hovered.index)}
                            x2={x(hovered.index)}
                            y1={pad.top}
                            y2={pad.top + plotH}
                            className="atria-connector-svg-guide"
                        />
                    )}

                    {line && (
                        <g key={drawKey}>
                            <path d={area} className="atria-connector-svg-area" fill="url(#atria-connector-area)" />
                            <path d={line} pathLength="1" className="atria-connector-svg-line" />
                            {1 === past.length && (
                                <circle cx={coords[0][0]} cy={coords[0][1]} r="4.5" className="atria-connector-svg-dot" />
                            )}
                        </g>
                    )}

                    {selected && (
                        <>
                            <line
                                x1={x(selected.index)}
                                x2={x(selected.index)}
                                y1={pad.top}
                                y2={pad.top + plotH}
                                className="atria-connector-svg-pin"
                            />
                            <circle
                                cx={x(selected.index)}
                                cy={y(selected.value)}
                                r="5.5"
                                className="atria-connector-svg-dot atria-connector-svg-dot-pin"
                            />
                        </>
                    )}

                    {hovered && !hovered.bucket.future && (
                        <circle cx={x(hovered.index)} cy={y(hovered.value)} r="5" className="atria-connector-svg-dot atria-connector-svg-focus" />
                    )}

                    {points.map((point) => (
                        <rect
                            key={point.bucket.key}
                            x={pad.left + point.index * step}
                            y={pad.top}
                            width={step}
                            height={plotH + pad.bottom}
                            className="atria-connector-svg-hit"
                            onMouseEnter={() => setHover(point.index)}
                            onClick={() => !point.bucket.future && onSelect(point.bucket)}
                        />
                    ))}
                </svg>
            )}

            {hovered && (
                <div className="atria-connector-tooltip" ref={tooltipRef}>
                    <p className="atria-connector-tooltip-title">{hovered.bucket.long}</p>
                    {hovered.bucket.future && (
                        <p className="atria-connector-tooltip-row">
                            <span>{__('Still to come', 'atria-connector')}</span>
                        </p>
                    )}
                    {!hovered.bucket.future && categories
                        .filter(({ key }) => hovered.bucket.categories[key].total > 0)
                        .map(({ key, label, color }) => (
                            <p key={key} className="atria-connector-tooltip-row">
                                <i className="atria-connector-swatch" style={{ background: color }} />
                                <span>{label}</span>
                                <b>{formatNumber(hovered.bucket.categories[key].total)}</b>
                            </p>
                        ))}
                    {!hovered.bucket.future && hovered.failed > 0 && (
                        <p className="atria-connector-tooltip-row">
                            <span>{__('Failed (of these)', 'atria-connector')}</span>
                            <b>{formatNumber(hovered.failed)}</b>
                        </p>
                    )}
                    {!hovered.bucket.future && (
                        <p className="atria-connector-tooltip-row atria-connector-tooltip-total">
                            <span>{__('Total', 'atria-connector')}</span>
                            <b>{formatNumber(hovered.value)}</b>
                        </p>
                    )}
                </div>
            )}
        </div>
    );
};

export default ActivityChart;
