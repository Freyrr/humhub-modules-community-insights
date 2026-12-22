/**
 * Charts of the Community Insights page: line and column charts drawn as
 * SVG from the data in the data-ci-chart attribute, without third-party
 * libraries. Each chart has a legend (two series or more), a crosshair with
 * a tooltip on hover, keyboard navigation (arrow keys) and, next to it, a
 * table with the same data rendered by the server.
 *
 * Colors come from CSS custom properties (--ci-series-N) that the
 * stylesheet sets for the light and the dark theme.
 *
 * @license AGPL-3.0-or-later
 */
humhub.module('communityInsights.charts', function (module, require, $) {
    var SVG = 'http://www.w3.org/2000/svg';
    var HEIGHT = 240;
    var MARGIN = {top: 12, right: 14, bottom: 30};
    var resizeTimer = null;

    var lang = function () {
        return document.documentElement.lang || undefined;
    };

    var text = function (key, fallback) {
        return (module.config.text && module.config.text[key]) || fallback;
    };

    var formatNumber = function (value, compact) {
        if (value === null || value === undefined) {
            return '–';
        }
        try {
            return new Intl.NumberFormat(lang(), compact ? {notation: 'compact', maximumFractionDigits: 1} : {}).format(value);
        } catch (e) {
            return String(value);
        }
    };

    // Decimal units, as the formatter of HumHub (sizeFormatBase 1000).
    var formatBytes = function (value) {
        if (value === null || value === undefined) {
            return '–';
        }
        var units = ['B', 'kB', 'MB', 'GB', 'TB', 'PB'];
        var i = 0;
        var v = value;
        while (Math.abs(v) >= 1000 && i < units.length - 1) {
            v /= 1000;
            i++;
        }
        var formatted;
        try {
            formatted = new Intl.NumberFormat(lang(), {maximumFractionDigits: i === 0 ? 0 : 1}).format(v);
        } catch (e) {
            formatted = v.toFixed(i === 0 ? 0 : 1);
        }
        return formatted + ' ' + units[i];
    };

    var formatValue = function (cfg, value, axis) {
        if (cfg.unit === 'bytes') {
            return formatBytes(value);
        }
        return formatNumber(value, axis && cfg.yMax >= 10000);
    };

    /**
     * Round tick values from 0 to at least max.
     */
    var niceTicks = function (max, count) {
        if (!(max > 0)) {
            return [0, 1];
        }
        var raw = max / count;
        var magnitude = Math.pow(10, Math.floor(Math.log10(raw)));
        var steps = [1, 2, 2.5, 5, 10];
        var step = magnitude;
        for (var i = 0; i < steps.length; i++) {
            // The values are counts: no step of 2.5.
            if (steps[i] * magnitude >= raw && (steps[i] * magnitude) % 1 === 0) {
                step = steps[i] * magnitude;
                break;
            }
        }
        if (step < 1) {
            step = 1;
        }
        var ticks = [];
        for (var v = 0; v <= max + step * 0.0001; v += step) {
            ticks.push(v);
        }
        if (ticks[ticks.length - 1] < max) {
            ticks.push(ticks[ticks.length - 1] + step);
        }
        return ticks;
    };

    var el = function (name, attrs, parent) {
        var node = document.createElementNS(SVG, name);
        Object.keys(attrs || {}).forEach(function (key) {
            node.setAttribute(key, attrs[key]);
        });
        if (parent) {
            parent.appendChild(node);
        }
        return node;
    };

    var color = function (index) {
        return 'var(--ci-series-' + ((index % 8) + 1) + ')';
    };

    /**
     * A column with its data end rounded (4px) and square at the baseline.
     */
    var columnPath = function (x, y, w, h, radius) {
        var r = Math.max(0, Math.min(radius, w / 2, h));
        return 'M' + x + ',' + (y + h)
            + 'V' + (y + r)
            + 'Q' + x + ',' + y + ' ' + (x + r) + ',' + y
            + 'H' + (x + w - r)
            + 'Q' + (x + w) + ',' + y + ' ' + (x + w) + ',' + (y + r)
            + 'V' + (y + h) + 'Z';
    };

    var isRebuilt = function (s, index) {
        return !!(s.rebuilt && s.rebuilt[index]);
    };

    var render = function (container) {
        var cfg;
        try {
            cfg = JSON.parse(container.getAttribute('data-ci-chart'));
        } catch (e) {
            return;
        }
        var n = cfg.labels.length;
        var series = cfg.series;
        if (!n || !series.length) {
            return;
        }

        // Highest value: per period the sum of the series when stacked.
        var yMax = 0;
        for (var i = 0; i < n; i++) {
            var sum = 0;
            series.forEach(function (s) {
                var v = s.values[i];
                if (typeof v === 'number') {
                    sum = cfg.stacked ? sum + v : Math.max(sum, v);
                }
            });
            yMax = Math.max(yMax, sum);
        }
        var ticks = niceTicks(yMax, 4);
        cfg.yMax = ticks[ticks.length - 1];

        // Drawn again on resize: the keyboard stays on the chart.
        var focused = container.contains(document.activeElement);
        container.innerHTML = '';
        container.style.position = 'relative';

        if (series.length > 1) {
            var legend = document.createElement('div');
            legend.className = 'ci-legend';
            series.forEach(function (s, index) {
                var item = document.createElement('span');
                item.className = 'ci-legend-item';
                var swatch = document.createElement('span');
                swatch.className = 'ci-swatch' + (cfg.type === 'line' ? ' ci-swatch-line' : '');
                swatch.style.background = color(index);
                item.appendChild(swatch);
                item.appendChild(document.createTextNode(s.label));
                legend.appendChild(item);
            });
            container.appendChild(legend);
        }

        var width = Math.max(260, container.clientWidth);
        var tickLabels = ticks.map(function (t) {
            return formatValue(cfg, t, true);
        });
        var left = 10 + Math.max.apply(null, tickLabels.map(function (l) {
            return l.length;
        })) * 7;
        var plotW = width - left - MARGIN.right;
        var plotH = HEIGHT - MARGIN.top - MARGIN.bottom;
        var y = function (v) {
            return MARGIN.top + plotH - (v / cfg.yMax) * plotH;
        };
        var band = plotW / n;
        var x = function (index) {
            if (cfg.type === 'column') {
                return left + band * (index + 0.5);
            }
            return n === 1 ? left + plotW / 2 : left + index * (plotW / (n - 1));
        };

        var svg = el('svg', {width: width, height: HEIGHT, viewBox: '0 0 ' + width + ' ' + HEIGHT, 'aria-hidden': 'true', 'class': 'ci-svg'});
        // The image is the drawing alone: what is inside an image is not read
        // by screen readers, so the legend, the tooltip and the values read
        // aloud stay next to it.
        var plot = document.createElement('div');
        plot.className = 'ci-plot';
        plot.setAttribute('role', 'img');
        plot.setAttribute('aria-label', container.getAttribute('data-ci-label') || '');
        plot.tabIndex = 0;
        plot.appendChild(svg);
        container.appendChild(plot);

        // Grid and y axis: hairlines, recessive.
        ticks.forEach(function (t, index) {
            el('line', {x1: left, x2: left + plotW, y1: y(t), y2: y(t), 'class': index === 0 ? 'ci-axis' : 'ci-grid'}, svg);
            var label = el('text', {x: left - 6, y: y(t) + 4, 'text-anchor': 'end', 'class': 'ci-tick'}, svg);
            label.textContent = tickLabels[index];
        });

        // X labels: as many as fit.
        var every = Math.max(1, Math.ceil(n / Math.max(1, Math.floor(plotW / 72))));
        for (var j = 0; j < n; j += every) {
            var xl = el('text', {x: x(j), y: HEIGHT - 8, 'text-anchor': n === 1 ? 'middle' : (j === 0 && cfg.type === 'line' ? 'start' : 'middle'), 'class': 'ci-tick'}, svg);
            xl.textContent = cfg.labels[j];
        }

        var columnClass = function (seg, k) {
            return (seg.rebuilt ? 'ci-rebuilt' : '') + (k === cfg.incomplete ? ' ci-incomplete' : '');
        };

        if (cfg.type === 'column') {
            var barW = Math.max(2, Math.min(24, band * 0.7));
            for (var k = 0; k < n; k++) {
                var base = 0;
                var segments = [];
                series.forEach(function (s, index) {
                    var v = s.values[k];
                    if (typeof v === 'number' && v > 0) {
                        segments.push({index: index, from: base, to: cfg.stacked ? base + v : v, rebuilt: isRebuilt(s, k)});
                        if (cfg.stacked) {
                            base += v;
                        }
                    }
                });
                if (!cfg.stacked) {
                    // Not stacked: side by side within the band.
                    var w = Math.max(2, Math.min(24, (band * 0.8) / series.length - 2));
                    segments.forEach(function (seg) {
                        var bx = x(k) - (series.length * (w + 2)) / 2 + seg.index * (w + 2) + 1;
                        el('path', {d: columnPath(bx, y(seg.to), w, y(0) - y(seg.to), 4), fill: color(seg.index), stroke: color(seg.index), 'class': columnClass(seg, k)}, svg);
                    });
                    continue;
                }
                segments.forEach(function (seg, position) {
                    var top = y(seg.to);
                    var bottom = y(seg.from);
                    // 2px surface gap between stacked segments.
                    var h = bottom - top - (position > 0 ? 2 : 0);
                    if (h <= 0) {
                        return;
                    }
                    var last = position === segments.length - 1;
                    el('path', {
                        d: last ? columnPath(x(k) - barW / 2, top, barW, h, 4) : 'M' + (x(k) - barW / 2) + ',' + top + 'h' + barW + 'v' + h + 'h' + (-barW) + 'Z',
                        fill: color(seg.index),
                        stroke: color(seg.index),
                        'class': columnClass(seg, k)
                    }, svg);
                });
            }
        } else {
            series.forEach(function (s, index) {
                // Segment by segment: dashed when one of its ends is rebuilt,
                // dotted towards a period not ended yet; consecutive
                // segments of the same style make one path.
                var order = [];
                var last = null;
                for (var p = 0; p < n - 1; p++) {
                    var a = s.values[p];
                    var b = s.values[p + 1];
                    if (typeof a !== 'number' || typeof b !== 'number') {
                        last = null;
                        continue;
                    }
                    var style = p + 1 === cfg.incomplete ? 'ci-line ci-line-incomplete'
                        : (isRebuilt(s, p) || isRebuilt(s, p + 1) ? 'ci-line ci-line-rebuilt' : 'ci-line');
                    if (style !== last) {
                        order.push({style: style, d: ''});
                    }
                    var path = order[order.length - 1];
                    path.d += (style !== last ? 'M' + x(p) + ',' + y(a) : '') + 'L' + x(p + 1) + ',' + y(b);
                    last = style;
                }
                order.forEach(function (path) {
                    el('path', {d: path.d, stroke: color(index), 'class': path.style}, svg);
                });
                // A single value has no line: a dot instead. The last value
                // gets an end dot.
                for (var p = n - 1; p >= 0; p--) {
                    if (typeof s.values[p] === 'number') {
                        el('circle', {cx: x(p), cy: y(s.values[p]), r: 4, fill: color(index), 'class': 'ci-dot'}, svg);
                        break;
                    }
                }
            });
        }

        // Hover layer: crosshair (lines) or band highlight (columns) and a tooltip.
        var cross = el('line', {y1: MARGIN.top, y2: MARGIN.top + plotH, 'class': 'ci-cross', visibility: 'hidden'}, svg);
        var tooltip = document.createElement('div');
        tooltip.className = 'ci-tooltip';
        tooltip.setAttribute('aria-hidden', 'true');
        tooltip.hidden = true;
        container.appendChild(tooltip);
        // The values reached with the keyboard, for screen readers.
        var spoken = document.createElement('div');
        spoken.className = 'visually-hidden';
        spoken.setAttribute('role', 'status');
        container.appendChild(spoken);
        var hit = el('rect', {x: left, y: MARGIN.top, width: plotW, height: plotH, fill: 'transparent'}, svg);

        var show = function (index) {
            var cx = x(index);
            cross.setAttribute('x1', cx);
            cross.setAttribute('x2', cx);
            if (cfg.type === 'column') {
                cross.setAttribute('class', 'ci-band');
                cross.setAttribute('stroke-width', Math.max(2, band));
            }
            cross.setAttribute('visibility', 'visible');
            var rows = '<div class="ci-tooltip-title"></div>';
            tooltip.innerHTML = rows;
            tooltip.firstChild.textContent = cfg.labels[index] + (index === cfg.incomplete ? ' (' + text('inProgress', 'in progress') + ')' : '');
            var total = 0;
            series.forEach(function (s, si) {
                var v = s.values[index];
                total += typeof v === 'number' ? v : 0;
                var row = document.createElement('div');
                row.className = 'ci-tooltip-row';
                var sw = document.createElement('span');
                sw.className = 'ci-swatch';
                sw.style.background = color(si);
                var name = document.createElement('span');
                name.className = 'ci-tooltip-name';
                name.textContent = s.label + (isRebuilt(s, index) ? ' *' : '');
                var value = document.createElement('span');
                value.className = 'ci-tooltip-value';
                value.textContent = formatValue(cfg, v, false);
                row.appendChild(sw);
                row.appendChild(name);
                row.appendChild(value);
                tooltip.appendChild(row);
            });
            if (cfg.stacked && series.length > 1) {
                var totalRow = document.createElement('div');
                totalRow.className = 'ci-tooltip-row ci-tooltip-total';
                totalRow.appendChild(document.createElement('span'));
                var tn = document.createElement('span');
                tn.className = 'ci-tooltip-name';
                tn.textContent = text('total', 'Total');
                var tv = document.createElement('span');
                tv.className = 'ci-tooltip-value';
                tv.textContent = formatValue(cfg, total, false);
                totalRow.appendChild(tn);
                totalRow.appendChild(tv);
                tooltip.appendChild(totalRow);
            }
            tooltip.hidden = false;
            var offset = svg.getBoundingClientRect().top - container.getBoundingClientRect().top;
            var tw = tooltip.offsetWidth;
            var tx = cx + 12 + tw > width ? cx - 12 - tw : cx + 12;
            tooltip.style.left = Math.max(0, tx) + 'px';
            tooltip.style.top = (offset + MARGIN.top) + 'px';
        };
        var hide = function () {
            cross.setAttribute('visibility', 'hidden');
            tooltip.hidden = true;
        };
        var indexAt = function (clientX) {
            var rect = svg.getBoundingClientRect();
            var px = clientX - rect.left;
            var index = cfg.type === 'column'
                ? Math.floor((px - left) / band)
                : Math.round((px - left) / (n === 1 ? 1 : plotW / (n - 1)));
            return Math.max(0, Math.min(n - 1, index));
        };
        hit.addEventListener('mousemove', function (e) {
            show(indexAt(e.clientX));
        });
        hit.addEventListener('mouseleave', hide);
        hit.addEventListener('touchstart', function (e) {
            if (e.touches.length) {
                show(indexAt(e.touches[0].clientX));
            }
        }, {passive: true});

        // Keyboard: focus the chart, then the arrow keys move along the periods.
        var current = n - 1;
        var speak = function () {
            spoken.textContent = Array.prototype.map.call(tooltip.children, function (row) {
                return Array.prototype.map.call(row.childNodes, function (part) {
                    return part.textContent;
                }).filter(Boolean).join(' ');
            }).join(', ');
        };
        plot.onkeydown = function (e) {
            if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
                current = Math.max(0, Math.min(n - 1, current + (e.key === 'ArrowLeft' ? -1 : 1)));
                show(current);
                speak();
                e.preventDefault();
            } else if (e.key === 'Escape') {
                hide();
            }
        };
        plot.onfocus = function () {
            show(current);
            speak();
        };
        plot.onblur = function () {
            hide();
            spoken.textContent = '';
        };
        if (focused) {
            plot.focus();
        }
    };

    var renderAll = function () {
        $('[data-ci-chart]').each(function () {
            render(this);
        });
    };

    var onResize = function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(renderAll, 150);
    };

    var init = function () {
        renderAll();
        window.addEventListener('resize', onResize);
    };

    var unload = function () {
        window.removeEventListener('resize', onResize);
        clearTimeout(resizeTimer);
    };

    module.initOnPjaxLoad = true;

    module.export({
        init: init,
        unload: unload,
        render: render
    });
});
