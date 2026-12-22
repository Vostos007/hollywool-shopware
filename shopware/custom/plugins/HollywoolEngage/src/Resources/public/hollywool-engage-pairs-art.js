// Pixi fallback drawings and the card surfaces shared with the WebP skin.
(function () {
    'use strict';
    // The twenty knitting motifs of the deck, snake_case names for the skin
    // atlas, one house colour each; the pair number picks the motif by modulo.
    var MOTIFS = [
        { key: 'heart', color: 0xA72B4B },
        { key: 'star', color: 0x6D4678 },
        { key: 'magnet', color: 0xBF3656 },
        { key: 'spool', color: 0x326CB8 },
        { key: 'ply_skein', color: 0x6E3B5C },
        { key: 'needles', color: 0x8A6F5C },
        { key: 'hook', color: 0xB07D3F },
        { key: 'markers', color: 0xC49A3A },
        { key: 'scissors', color: 0x904125 },
        { key: 'tape_measure', color: 0x2F6D6A },
        { key: 'button', color: 0xD9CFC0 },
        { key: 'sock', color: 0x904125 },
        { key: 'mitten', color: 0x4E5340 },
        { key: 'sweater', color: 0x30684F },
        { key: 'hat', color: 0x6E3B5C },
        { key: 'circular_needles', color: 0x593661 },
        { key: 'basket', color: 0x9C6942 },
        { key: 'winder', color: 0x8B5C42 },
        { key: 'yarn_ball', color: 0xC49A3A },
        { key: 'thimble', color: 0xC89B3C }
    ];

    var LINEN = 0xFDFCF7;
    var DARK_SURFACE = 0x362D27;
    var DARK_STITCH = 0x51443B;
    var GOLD = 0xC49A3A;

    function drawDepth(g, size) {
        var half = size / 2;
        g.roundRect(-half + 1, -half + 6, size + 1, size, size * 0.13);
        g.fill({ color: 0x170F0C, alpha: 0.67 });
        g.roundRect(-half, -half + 2, size, size + 3, size * 0.12);
        g.fill({ color: 0x6C4736 });
        g.roundRect(-half, -half + 1, size, size + 1, size * 0.12);
        g.fill({ color: 0x694B3B });
    }

    function drawBack(g, size) {
        g.clear();
        var half = size / 2;
        g.roundRect(-half, -half, size, size, size * 0.12);
        g.fill({ color: DARK_SURFACE });
        g.stroke({ width: 2, color: DARK_STITCH });
        // The stockinette knit: columns of stacked chevron stitches.
        var cols = 4;
        var stitch = Math.max(2, size * 0.045);
        for (var c = 0; c < cols; c++) {
            var x = -half + size * (0.22 + 0.19 * c);
            for (var v = 0; v < 4; v++) {
                var y = -half + size * (0.2 + 0.19 * v);
                g.moveTo(x - size * 0.085, y);
                g.lineTo(x, y + size * 0.075);
                g.lineTo(x + size * 0.085, y);
                g.stroke({ width: stitch, color: DARK_STITCH, alpha: 0.85 });
            }
        }
        // One glossy strip of light along the top edge.
        g.roundRect(-half + 5, -half + 4, size - 10, size * 0.16, size * 0.08);
        g.fill({ color: 0xF4EDE5, alpha: 0.07 });
    }

    function drawFaceBase(g, size, color) {
        g.clear();
        var half = size / 2;
        g.roundRect(-half, -half, size, size, size * 0.12);
        g.fill({ color: 0xBEA991 });
        g.roundRect(-half + 1, -half + 1, size - 2, size - 5, size * 0.11);
        g.fill({ color: 0xF6EBDD });
        g.stroke({ width: 1.5, color: color, alpha: 0.52 });
        // Soft inner shade and a top gloss keep the card tactile.
        g.roundRect(-half + 5, -half + 5, size - 10, size - 10, size * 0.09);
        g.stroke({ width: 1, color: color, alpha: 0.35 });
        g.moveTo(-half + 8, -half + size * 0.3);
        g.quadraticCurveTo(0, -half + size * 0.12, half - 8, -half + size * 0.3);
        g.stroke({ width: 2, color: 0xFFFFFF, alpha: 0.5 });
    }

    function line(g, x1, y1, x2, y2, width, color, alpha) {
        g.moveTo(x1, y1);
        g.lineTo(x2, y2);
        g.stroke({ width: width, color: color, alpha: alpha === undefined ? 1 : alpha });
    }

    // Every motif draws inside a box of r = size * 0.36 around the centre, in
    // the house colour of its table entry on the linen face. Each figure gets
    // its own gloss highlight and a grounded shadow ellipse, the shared recipe
    // of the glossy stage look.
    function drawMotif(g, motifIndex, size) {
        var motif = MOTIFS[motifIndex % MOTIFS.length];
        var color = motif.color;
        var r = size * 0.36;
        var key = motif.key;
        g.clear();
        // The grounded shadow under every figure.
        g.ellipse(0, r * 0.92, r * 0.8, r * 0.16);
        g.fill({ color: 0x4A322B, alpha: 0.18 });

        if (key === 'heart') {
            g.moveTo(0, r * 0.78);
            g.quadraticCurveTo(-r * 1.35, -r * 0.08, -r * 0.69, -r * 0.61);
            g.quadraticCurveTo(-r * 0.34, -r * 0.91, 0, -r * 0.43);
            g.quadraticCurveTo(r * 0.34, -r * 0.91, r * 0.69, -r * 0.61);
            g.quadraticCurveTo(r * 1.35, -r * 0.08, 0, r * 0.78);
            g.fill({ color: color });
        } else if (key === 'star') {
            for (var point = 0; point < 10; point++) {
                var angle = point * Math.PI / 5 - Math.PI / 2;
                var radius = r * (point % 2 ? 0.43 : 0.92);
                if (point === 0) { g.moveTo(0, -radius); }
                else { g.lineTo(Math.cos(angle) * radius, Math.sin(angle) * radius); }
            }
            g.closePath();
            g.fill({ color: color });
        } else if (key === 'magnet') {
            g.moveTo(-r * 0.62, -r * 0.65);
            g.lineTo(-r * 0.62, r * 0.05);
            g.quadraticCurveTo(-r * 0.62, r * 1.13, 0, r * 0.67);
            g.quadraticCurveTo(r * 0.62, r * 1.13, r * 0.62, r * 0.05);
            g.lineTo(r * 0.62, -r * 0.65);
            g.stroke({ width: r * 0.30, color: color });
            line(g, -r * 0.62, -r * 0.65, -r * 0.62, -r * 0.40, r * 0.31, 0x7B7B7B);
            line(g, r * 0.62, -r * 0.65, r * 0.62, -r * 0.40, r * 0.31, 0x7B7B7B);
        } else if (key === 'spool') {
            g.roundRect(-r * 0.45, -r * 0.72, r * 0.9, r * 1.44, r * 0.2);
            g.fill({ color: color });
            for (var thread = -2; thread <= 2; thread++) {
                line(g, -r * 0.44, thread * r * 0.21, r * 0.44, (thread - 0.3) * r * 0.21,
                    r * 0.08, 0xFFFFFF, 0.48);
            }
            g.ellipse(0, r * 0.66, r * 0.67, r * 0.2);
            g.fill({ color: 0x385575 });
            g.ellipse(0, -r * 0.68, r * 0.67, r * 0.2);
            g.fill({ color: 0x547BB0 });
        } else if (key === 'ply_skein') {
            g.ellipse(0, 0, r * 0.87, r * 0.48);
            g.fill({ color: color });
            for (var wrap = -2; wrap <= 2; wrap++) {
                g.moveTo(-r * 0.68, wrap * r * 0.15);
                g.quadraticCurveTo(0, wrap * r * 0.15 + r * 0.13, r * 0.68, wrap * r * 0.12);
                g.stroke({ width: r * 0.07, color: 0xFFFFFF, alpha: 0.44 });
            }
            line(g, 0, -r * 0.47, 0, r * 0.47, r * 0.23, LINEN);
        } else if (key === 'needles') {
            line(g, -r * 0.8, -r * 0.7, r * 0.7, r * 0.75, r * 0.16, color);
            line(g, r * 0.8, -r * 0.7, -r * 0.7, r * 0.75, r * 0.16, color);
            g.circle(-r * 0.8, -r * 0.7, r * 0.16);
            g.fill({ color: 0x4A322B });
            g.circle(r * 0.8, -r * 0.7, r * 0.16);
            g.fill({ color: 0x4A322B });
            g.roundRect(-r * 0.53, -r * 0.03, r * 1.06, r * 0.78, r * 0.1);
            g.fill({ color: 0xA72B4B });
            for (var stitch = -1; stitch < 2; stitch++) {
                line(g, stitch * r * 0.24, r * 0.09, stitch * r * 0.24, r * 0.62, r * 0.07, 0xF5C4BE);
            }
            g.ellipse(-r * 0.3, -r * 0.45, r * 0.26, r * 0.1);
            g.fill({ color: 0xFFFFFF, alpha: 0.4 });
        } else if (key === 'hook') {
            line(g, -r * 0.85, -r * 0.55, r * 0.45, r * 0.6, r * 0.17, color);
            g.moveTo(r * 0.45, r * 0.6);
            g.quadraticCurveTo(r * 0.95, r * 0.45, r * 0.55, r * 0.05);
            g.stroke({ width: r * 0.17, color: color });
            g.roundRect(-r * 0.95, -r * 0.7, r * 0.3, r * 0.5, r * 0.12);
            g.fill({ color: 0x4A322B });
            g.moveTo(-r * 0.6, -r * 0.2);
            g.quadraticCurveTo(-r * 0.1, r * 0.15, r * 0.15, -r * 0.1);
            g.stroke({ width: r * 0.08, color: 0x6B5850, alpha: 0.8 });
            g.ellipse(-r * 0.35, -r * 0.35, r * 0.28, r * 0.1);
            g.fill({ color: 0xFFFFFF, alpha: 0.45 });
        } else if (key === 'markers') {
            var mx = [-r * 0.45, 0, r * 0.45];
            for (var m = 0; m < mx.length; m++) {
                g.circle(mx[m], -r * 0.15, r * 0.3);
                g.stroke({ width: r * 0.13, color: m === 1 ? GOLD : color });
                line(g, mx[m], r * 0.15, mx[m], r * 0.85, r * 0.12, m === 1 ? GOLD : color);
            }
            g.ellipse(-r * 0.2, -r * 0.45, r * 0.24, r * 0.09);
            g.fill({ color: 0xFFFFFF, alpha: 0.45 });
        } else if (key === 'scissors') {
            line(g, -r * 0.48, r * 0.42, r * 0.69, -r * 0.83, r * 0.17, 0x7E828D);
            line(g, r * 0.48, r * 0.42, -r * 0.69, -r * 0.83, r * 0.17, 0x9A9DA5);
            g.circle(-r * 0.5, r * 0.55, r * 0.28);
            g.stroke({ width: r * 0.17, color: color });
            g.circle(r * 0.5, r * 0.55, r * 0.28);
            g.stroke({ width: r * 0.17, color: color });
            g.circle(0, -r * 0.11, r * 0.115);
            g.fill({ color: GOLD });
        } else if (key === 'tape_measure') {
            g.roundRect(-r * 0.75, -r * 0.6, r * 1.5, r * 1.2, r * 0.3);
            g.fill({ color: color });
            g.circle(0, 0, r * 0.4);
            g.fill({ color: LINEN });
            g.circle(0, 0, r * 0.18);
            g.fill({ color: 0x4A322B });
            g.roundRect(-r * 0.75, r * 0.5, r * 1.5, r * 0.18, r * 0.05);
            g.fill({ color: 0xF4EDE5, alpha: 0.9 });
            for (var tick = -2; tick <= 2; tick++) {
                line(g, tick * r * 0.2, r * 0.52, tick * r * 0.2, r * 0.62, r * 0.05, 0x4A322B);
            }
            g.ellipse(-r * 0.3, -r * 0.35, r * 0.3, r * 0.11);
            g.fill({ color: 0xFFFFFF, alpha: 0.5 });
        } else if (key === 'button') {
            g.circle(0, 0, r * 0.8);
            g.fill({ color: color });
            g.circle(0, 0, r * 0.8);
            g.stroke({ width: r * 0.12, color: 0x4A322B, alpha: 0.4 });
            g.circle(0, 0, r * 0.58);
            g.stroke({ width: r * 0.07, color: 0x4A322B, alpha: 0.25 });
            var holes = [[-1, -1], [1, -1], [-1, 1], [1, 1]];
            for (var h = 0; h < holes.length; h++) {
                g.circle(holes[h][0] * r * 0.28, holes[h][1] * r * 0.28, r * 0.09);
                g.fill({ color: 0x4A322B });
            }
            g.ellipse(-r * 0.3, -r * 0.32, r * 0.3, r * 0.12);
            g.fill({ color: 0xFFFFFF, alpha: 0.55 });
        } else if (key === 'sock') {
            g.moveTo(-r * 0.55, -r * 0.85);
            g.lineTo(r * 0.1, -r * 0.85);
            g.lineTo(r * 0.1, r * 0.35);
            g.quadraticCurveTo(r * 0.1, r * 0.85, -r * 0.45, r * 0.85);
            g.quadraticCurveTo(-r * 0.85, r * 0.85, -r * 0.85, r * 0.4);
            g.lineTo(-r * 0.55, r * 0.15);
            g.closePath();
            g.fill({ color: color });
            for (var rib = 0; rib < 3; rib++) {
                line(g, -r * 0.55 + rib * r * 0.22, -r * 0.82, -r * 0.55 + rib * r * 0.22, -r * 0.55, r * 0.07, 0xFFFFFF, 0.5);
            }
            line(g, -r * 0.5, r * 0.35, r * 0.05, r * 0.35, r * 0.09, 0xFFFFFF, 0.4);
            g.ellipse(-r * 0.25, -r * 0.6, r * 0.28, r * 0.1);
            g.fill({ color: 0xFFFFFF, alpha: 0.5 });
        } else if (key === 'mitten') {
            g.roundRect(-r * 0.55, -r * 0.55, r * 1.0, r * 1.15, r * 0.4);
            g.fill({ color: color });
            g.roundRect(-r * 0.85, -r * 0.1, r * 0.5, r * 0.65, r * 0.25);
            g.fill({ color: color });
            g.roundRect(-r * 0.55, -r * 0.75, r * 1.0, r * 0.25, r * 0.1);
            g.fill({ color: 0x4A322B, alpha: 0.35 });
            line(g, -r * 0.3, -r * 0.5, -r * 0.3, r * 0.5, r * 0.07, 0xFFFFFF, 0.45);
            line(g, r * 0.05, -r * 0.5, r * 0.05, r * 0.5, r * 0.07, 0xFFFFFF, 0.45);
            g.ellipse(-r * 0.2, -r * 0.25, r * 0.3, r * 0.11);
            g.fill({ color: 0xFFFFFF, alpha: 0.5 });
        } else if (key === 'sweater') {
            g.roundRect(-r * 0.55, -r * 0.35, r * 1.1, r * 1.05, r * 0.25);
            g.fill({ color: color });
            g.roundRect(-r * 0.95, -r * 0.3, r * 0.45, r * 0.75, r * 0.18);
            g.fill({ color: color });
            g.roundRect(r * 0.5, -r * 0.3, r * 0.45, r * 0.75, r * 0.18);
            g.fill({ color: color });
            g.circle(0, -r * 0.35, r * 0.3);
            g.fill({ color: 0x4A322B });
            for (var knit = -1; knit <= 1; knit++) {
                line(g, knit * r * 0.3, -r * 0.2, knit * r * 0.3, r * 0.6, r * 0.07, 0xFFFFFF, 0.4);
            }
            g.ellipse(-r * 0.25, -r * 0.1, r * 0.3, r * 0.11);
            g.fill({ color: 0xFFFFFF, alpha: 0.5 });
        } else if (key === 'hat') {
            g.moveTo(-r * 0.65, r * 0.45);
            g.quadraticCurveTo(-r * 0.6, -r * 0.85, 0, -r * 0.85);
            g.quadraticCurveTo(r * 0.6, -r * 0.85, r * 0.65, r * 0.45);
            g.closePath();
            g.fill({ color: color });
            g.roundRect(-r * 0.72, r * 0.35, r * 1.44, r * 0.35, r * 0.12);
            g.fill({ color: 0x4A322B, alpha: 0.4 });
            g.circle(0, -r * 0.9, r * 0.22);
            g.fill({ color: 0xF4EDE5 });
            g.ellipse(-r * 0.25, -r * 0.2, r * 0.26, r * 0.1);
            g.fill({ color: 0xFFFFFF, alpha: 0.5 });
        } else if (key === 'circular_needles') {
            g.moveTo(-r * 0.49, -r * 0.18);
            g.quadraticCurveTo(-r * 0.91, r * 0.88, 0, r * 0.86);
            g.quadraticCurveTo(r * 0.91, r * 0.88, r * 0.49, -r * 0.18);
            g.stroke({ width: r * 0.13, color: color });
            line(g, -r * 0.49, -r * 0.18, -r * 0.77, -r * 0.85, r * 0.16, 0x898A94);
            line(g, r * 0.49, -r * 0.18, r * 0.77, -r * 0.85, r * 0.16, 0x898A94);
        } else if (key === 'basket') {
            g.moveTo(-r * 0.88, -r * 0.25);
            g.quadraticCurveTo(-r * 0.68, r * 0.91, 0, r * 0.71);
            g.quadraticCurveTo(r * 0.68, r * 0.91, r * 0.88, -r * 0.25);
            g.fill({ color: color });
            g.ellipse(0, -r * 0.28, r * 0.90, r * 0.34);
            g.fill({ color: 0x523B2C });
            g.ellipse(0, -r * 0.28, r * 0.85, r * 0.30);
            g.stroke({ width: r * 0.11, color: GOLD });
            for (var weave = -1; weave <= 1; weave++) {
                g.moveTo(-r * 0.66, weave * r * 0.2 + r * 0.17);
                g.quadraticCurveTo(0, weave * r * 0.2 + r * 0.6, r * 0.66, weave * r * 0.2 + r * 0.17);
                g.stroke({ width: r * 0.065, color: 0xE2B87E });
            }
        } else if (key === 'winder') {
            g.moveTo(-r * 0.4, r * 0.31);
            g.lineTo(-r * 0.22, -r * 0.66);
            g.lineTo(r * 0.14, -r * 0.66);
            g.lineTo(r * 0.39, r * 0.31);
            g.closePath();
            g.fill({ color: 0x385C91 });
            g.roundRect(-r * 0.69, r * 0.25, r * 1.38, r * 0.39, r * 0.16);
            g.fill({ color: color });
            line(g, r * 0.48, r * 0.43, r * 0.86, r * 0.12, r * 0.12, 0x898A94);
            g.circle(r * 0.86, r * 0.10, r * 0.15);
            g.fill({ color: color });
            line(g, -r * 0.55, r * 0.35, -r * 0.75, -r * 0.73, r * 0.09, 0x898A94);
        } else if (key === 'yarn_ball') {
            g.circle(0, 0, r * 0.8);
            g.fill({ color: color });
            g.moveTo(-r * 0.75, -r * 0.15);
            g.quadraticCurveTo(0, r * 0.35, r * 0.75, -r * 0.25);
            g.stroke({ width: r * 0.11, color: 0xFFFFFF, alpha: 0.55 });
            g.moveTo(-r * 0.7, r * 0.3);
            g.quadraticCurveTo(0, -r * 0.25, r * 0.7, r * 0.2);
            g.stroke({ width: r * 0.11, color: 0xFFFFFF, alpha: 0.35 });
            g.moveTo(r * 0.65, r * 0.55);
            g.quadraticCurveTo(r * 1.05, r * 0.75, r * 0.8, r * 0.95);
            g.stroke({ width: r * 0.08, color: 0x6B5850 });
            g.ellipse(-r * 0.3, -r * 0.35, r * 0.28, r * 0.12);
            g.fill({ color: 0xFFFFFF, alpha: 0.6 });
        } else if (key === 'thimble') {
            g.moveTo(-r * 0.63, r * 0.64);
            g.lineTo(-r * 0.41, -r * 0.47);
            g.quadraticCurveTo(0, -r * 1.01, r * 0.41, -r * 0.47);
            g.lineTo(r * 0.63, r * 0.64);
            g.fill({ color: color });
            g.ellipse(0, r * 0.65, r * 0.65, r * 0.20);
            g.fill({ color: 0x77583C });
            for (var row = -1; row < 2; row++) {
                for (var col = -1; col < 2; col++) {
                    g.circle(col * r * 0.23, row * r * 0.25, r * 0.055);
                    g.fill({ color: 0x77583C });
                }
            }
        }
    }

    var api = {
        MOTIFS: MOTIFS,
        drawDepth: drawDepth,
        drawBack: drawBack,
        drawFaceBase: drawFaceBase,
        drawMotif: drawMotif
    };

    if (typeof window !== 'undefined') {
        window.HwPairsArt = api;
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
})();
