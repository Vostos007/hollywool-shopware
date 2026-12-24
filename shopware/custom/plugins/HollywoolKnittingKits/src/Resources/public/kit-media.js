// Kit page script (HollywoolKnittingKits, V109 #kit). Loaded by page/kit/index.html.twig only.
'use strict';
// Colour try-on without generated pixels: the real close-up of the knitted fabric is recoloured
// per yarn zone. Zone masks and each zone's mean OKLab are prepared offline
// (scripts/kit_tryon/prepare_masks.py); the shade colour is the mean OKLab of its skein photo
// (scripts/kit_tryon/shade_colour.py). Per pixel, in OKLab:
//   L' = L_target + k·(L − L̄_zone), squeezed smoothly only near black and white;
//   C' = C_target · C / C̄_zone (faded to C_target on a near-grey zone); hue = target hue;
// a light target with a wide zone spread would push L' of almost every pixel past the highlight
// knee (flat glow). On the page each zone is fitted to its shade (zoneFit, round 8d): the
// zone as shown, measured like the skein photo (robust mean), gets the shade's L, a, b, the
// folds keep at least fitFolds of the photo's spread; zones without a pixel sample keep the
// older fitLightness. Back to sRGB with chroma reduced to the gamut boundary (never channel clipping), blended by the
// soft masks in linear light. One WebGL2 fragment shader does it; canvas 2D runs the same
// functions when WebGL2 is missing. Python reference and tests: scripts/kit_tryon/colour.py,
// tests/scripts/test_kit_tryon_colour.py (the numbers in TRYON must match colour.py).
// OKLab matrices: Björn Ottosson, https://bottosson.github.io/posts/oklab/
window.HWTryOn = (() => {
 const TRYON = { k: 1.0, chromaEps: 0.02, chromaRatioMax: 2.5, kneeLo: 0.12, kneeHi: 0.94, cap: 0.96, capShare: 0.5, lightFrom: 0.8, lhiMin: 0.001, steps: 12, zones: 8, fitSample: 128, fitPool: 8192, fitCore: [0.99, 0.9, 0.5], fitCoreMin: 200, fitTSteps: 4, fitKSteps: 2, fitKMax: 3, fitFolds: 0.6, fitAbRounds: 1, fitEps: 1e-12, fitWarm: 0.05, fitWarmSteps: 2, fitSweeps: 3, fitSweepTol: 1e-7, liftMin: 0.25, liftRamp: 0.25, liftKnee: 0.04, liftKd: 1.3 };
 const clamp = (x, lo = 0, hi = 1) => Math.min(hi, Math.max(lo, x));
 const toLinear = (c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
 const toSrgb = (c) => { const x = clamp(c); return x <= 0.0031308 ? 12.92 * x : 1.055 * x ** (1 / 2.4) - 0.055; };
 const LIN = Float64Array.from({ length: 256 }, (_, n) => toLinear(n / 255));
 function oklab(r, g, b) { // linear sRGB → OKLab
  const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
  const m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
  const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
  return [0.2104542553 * l + 0.7936177850 * m - 0.0040720468 * s, 1.9779984951 * l - 2.4285922050 * m + 0.4505937099 * s, 0.0259040371 * l + 0.7827717662 * m - 0.8086757660 * s];
 }
 function linear(L, a, b) { // OKLab → linear sRGB (may leave the gamut)
  const l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3;
  const m = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3;
  const s = (L - 0.0894841775 * a - 1.2914855480 * b) ** 3;
  return [4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s, -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s, -0.0041960863 * l - 0.7034186147 * m + 1.7076147010 * s];
 }
 const fits = (c) => c.every((v) => v >= 0 && v <= 1);
 function gamutFit(L, a, b) { // chroma bisection at fixed L and hue: lands on the gamut boundary
  const c = linear(L, a, b);
  if (fits(c)) return c;
  let lo = 0, hi = 1;
  for (let j = 0; j < TRYON.steps; j++) { const m = (lo + hi) / 2; if (fits(linear(L, a * m, b * m))) lo = m; else hi = m; }
  return linear(L, a * lo, b * lo).map((v) => clamp(v));
 }
 function softLightness(target, dev, k = TRYON.k) {
  const x = target + k * dev, lo = TRYON.kneeLo, hi = TRYON.kneeHi;
  if (x < lo) return lo * Math.exp((x - lo) / lo);
  if (x > hi) return 1 - (1 - hi) * Math.exp(-(x - hi) / (1 - hi));
  return x;
 }
 // Light shade fit: only targets above lightFrom move (mid and dark shades never change). The
 // excess over max(lightFrom, cap - k*dev95) is shared: capShare shifts the target down, the
 // rest lowers k by the excess over devMax = max(1 - zL, dev95); no zone pixel is brighter
 // than white (dev <= 1 - zL <= devMax), so a lighter target never darkens a pixel and te
 // strictly grows with T. dev95 = the zone's lHi from zones.json; anything but a finite number
 // in [lhiMin, 1] (a bad hand-edit, Infinity from 1e400, a string, a float below lhiMin) means
 // no lHi: pair unchanged.
 const validHi = (x) => typeof x === 'number' && Number.isFinite(x) && x >= TRYON.lhiMin && x <= 1;
 function fitLightness(t, k, dev95, zL) {
  if (!validHi(dev95)) return [t, k];
  const t0 = Math.max(TRYON.lightFrom, TRYON.cap - k * dev95);
  const excess = t - t0;
  if (excess <= 0) return [t, k];
  const devMax = Math.max(1 - zL, dev95);
  return [t - TRYON.capShare * excess, Math.max(0, k - (1 - TRYON.capShare) * excess / devMax)];
 }
 function chromaRatio(c, zoneC) {
  const zc = Math.max(zoneC, 1e-6), eps = TRYON.chromaEps;
  const raw = clamp(c / Math.max(zc, eps), 0, TRYON.chromaRatioMax);
  let w = clamp((zc - eps / 2) / (eps * 1.5));
  w = w * w * (3 - 2 * w);
  return 1 + w * (raw - 1);
 }
 // One pixel (OKLab) of a zone with mean `zone` recoloured to `target` (both OKLab) → OKLab.
 // hi: the zone's lHi (P95 lightness above the mean) from zones.json; undefined = old behaviour.
 // fit: [T_eff, k_eff(, a_eff, b_eff)] from zoneFit; given, it replaces fitLightness.
 // Light lift over a darker zone (colour.py lift_dev, prototype A): lift = target L - zone L. Above
 // lHi (only a valid one) a soft knee of scale liftKnee; below zero the shadows times kd. r ramps
 // 0 -> 1 from liftMin to liftMin + liftRamp. Called only when lift > liftMin: otherwise unchanged.
 function liftDev(dev, lift, hi) {
  const r = Math.min(Math.max((lift - TRYON.liftMin) / TRYON.liftRamp, 0), 1);
  let d = dev;
  if (validHi(hi) && d > hi) {
   const e = d - hi;
   d = hi + (1 - r) * e + r * TRYON.liftKnee * Math.tanh(e / TRYON.liftKnee);
  }
  const kd = 1 + (TRYON.liftKd - 1) * r;
  return d < 0 ? d * kd : d;
 }
 // Variant Q (colour.py q_lab, zone_fit Q): the zone's L takes the yarn line's L distribution. The
 // shape is zones.json skeinShape {ref, a[17], b[17]}: offset_k(L) = a_k + b_k (L - ref) for the 17
 // quantiles P0..P100 of the skein's L. A fit with src/tgt knots (fit.src) is Q: L by np.interp of
 // the zone's quantile -> target quantile; chroma and hue from the target a, b, as the page does.
 function validShape(s) {
  const num = (v) => typeof v === 'number' && Number.isFinite(v);
  try {
   if (!s || typeof s !== 'object' || Array.isArray(s)) return false;
   if (!Object.keys(s).every((k) => ['ref', 'a', 'b', 'source'].includes(k)) || !['ref', 'a', 'b'].every((k) => k in s)) return false;
   if ('source' in s && typeof s.source !== 'string') return false;
   const { a, b, ref } = s;
   if (!Array.isArray(a) || !Array.isArray(b) || a.length !== 17 || b.length !== 17 || !num(ref) || ref < 0 || ref > 1) return false;
   for (let i = 0; i < 17; i++) if (!num(a[i]) || Math.abs(a[i]) > 1 || !num(b[i]) || Math.abs(b[i]) > 1) return false;
   return true;
  } catch (e) { return false; }
 }
 // Every Q knot a finite number in [0, 1] (explicit index loop, as colour.py _q_nodes_ok); anything else: false.
 function qNodesOk(qf) {
  try {
   for (const key of ['src', 'tgt']) for (let i = 0; i < 17; i++) {
    const v = qf[key][i];
    if (typeof v !== 'number' || !Number.isFinite(v) || v < 0 || v > 1) return false;
   }
   return true;
  } catch (e) { return false; }
 }
 // Every Q knot finite and inside [0, 1]; otherwise the zone takes the old path (as colour.py _q_nodes_ok).
 function shapeOffsets(s, L) { return s.a.map((a, k) => a + s.b[k] * (L - s.ref)); }
 function isQ(f) { return !!f && Array.isArray(f.src) && Array.isArray(f.tgt); }
 function qInterp(x, xs, ys) {
  if (x <= xs[0]) return ys[0];
  const n = xs.length;
  if (x >= xs[n - 1]) return ys[n - 1];
  let k = 0;
  while (x > xs[k + 1]) k++;
  return ys[k] + (x - xs[k]) * (ys[k + 1] - ys[k]) / (xs[k + 1] - xs[k]);
 }
 function cummax(a) { let m = -Infinity; return a.map((v) => (m = Math.max(m, v))); }
 function qLab(lab, zone, target, qf) {
  const ta = target[1], tb = target[2], tC = Math.hypot(ta, tb), h = Math.atan2(tb, ta);
  const C = tC * chromaRatio(Math.hypot(lab[1], lab[2]), Math.hypot(zone[1], zone[2]));
  const tgt = qf.mono || (qf.mono = cummax(qf.tgt));
  return [qInterp(lab[0], qf.src, tgt), C * Math.cos(h), C * Math.sin(h)];
 }
 function recolourLab(lab, zone, target, k = TRYON.k, hi, fit) {
  if (isQ(fit)) return qLab(lab, zone, target, fit);
  const ta = fit && fit.length > 3 ? fit[2] : target[1], tb = fit && fit.length > 3 ? fit[3] : target[2];
  const h = Math.atan2(tb, ta);
  const C = Math.hypot(ta, tb) * chromaRatio(Math.hypot(lab[1], lab[2]), Math.hypot(zone[1], zone[2]));
  const [te, ke] = fit || fitLightness(target[0], k, hi, zone[0]);
  let dev = lab[0] - zone[0];
  if (target[0] - zone[0] > TRYON.liftMin) dev = liftDev(dev, target[0] - zone[0], hi);
  return [softLightness(te, dev, ke), C * Math.cos(h), C * Math.sin(h)];
 }
 // Zone fit (rounds 8d-8f; colour.py zone_fit is the reference, same steps): the zone as the
 // page shows it - recoloured, gamut fitted, blended by the masks with the other zones at their
 // shades (render2d's blend) - is measured like a skein photo (robust mean: P3..P97 of L, C up
 // to P98, mask-weighted) and must have the shade's colour. zoneSample takes zone j's interior
 // (mask >= 0.99, else 0.9, else 0.5 with at least fitCoreMin pixels; pixels no other zone
 // touches first), thinned to fitPool, and of it fitSample pixels at even luma quantiles, with every
 // zone's mask there. zoneFit finds the L offset by false position, raises k while the folds
 // (P95 - P5 of L) are under fitFolds of the photo's (the mean wins past fitKMax), then moves
 // the target's a, b by the rendered miss. One synchronous fit, no stages. null: no fit, old path.
 const Q_POINTS = Array.from({ length: 17 }, (_, i) => 100 * i / 16), Q_EPS = 1e-7;
 const validMean = (x) => Array.isArray(x) && x.length === 3 && x.every((v) => typeof v === 'number' && Number.isFinite(v));
 const finiteFit = (f) => Array.isArray(f) && f.length === 4 && f.every((v) => typeof v === 'number' && Number.isFinite(v));
 function zoneSample(photo, masks, j, n, count = j + 1) {
  const layer = (i) => Math.floor(i / 4) * n * 4 + (i % 4), off = layer(j);
  const alone = (p) => { for (let z = 0; z < count; z++) if (z !== j && masks[layer(z) + 4 * p] > 0) return false; return true; };
  let idx = [];
  for (let p = 0; p < n; p++) if (masks[off + 4 * p] > 0) idx.push(p);
  for (const core of TRYON.fitCore) { // the zone's interior: the buyer sees the body, the edge is blended
   const inner = idx.filter((p) => masks[off + 4 * p] / 255 >= core), pure = inner.filter(alone);
   const pick = pure.length >= TRYON.fitCoreMin ? pure : inner.length >= TRYON.fitCoreMin ? inner : null;
   if (pick) { idx = pick; break; }
  }
  if (idx.length > TRYON.fitPool) { const step = Math.ceil(idx.length / TRYON.fitPool); idx = idx.filter((_, i) => i % step === 0); } // a pool to sort
  const N = idx.length, F = TRYON.fitSample;
  if (N > F) { // luma quantiles (integer Rec. 709 weights on the bytes, ties by position)
   const keys = Float64Array.from(idx, (p) => (2126 * photo[4 * p] + 7152 * photo[4 * p + 1] + 722 * photo[4 * p + 2]) * n + p).sort();
   idx = Array.from({ length: F }, (_, i) => keys[Math.floor((2 * i + 1) * N / (2 * F))] % n).sort((x, y) => x - y);
  }
  const lab = new Float64Array(3 * idx.length), lin = new Float64Array(3 * idx.length), m = new Float64Array(idx.length);
  const mz = new Float64Array(idx.length * count); // every zone's mask at the sample pixels
  let touched = false; // another zone's mask reaches a sample pixel: the fit depends on it
  idx.forEach((p, i) => {
   const c = [LIN[photo[4 * p]], LIN[photo[4 * p + 1]], LIN[photo[4 * p + 2]]];
   lin.set(c, 3 * i); lab.set(oklab(...c), 3 * i); m[i] = masks[off + 4 * p] / 255;
   for (let z = 0; z < count; z++) { mz[i * count + z] = masks[layer(z) + 4 * p] / 255; if (z !== j && mz[i * count + z] > 0) touched = true; }
  });
  return { lab, lin, m, mz, count, j, n: idx.length, touched };
 }
 const percentile = (arr, p) => { // numpy's linear percentile
  const s = Float64Array.from(arr).sort(), pos = (s.length - 1) * p / 100, lo = Math.floor(pos), hi = Math.min(lo + 1, s.length - 1);
  return s[lo] + (s[hi] - s[lo]) * (pos - lo);
 };
 // The other zones' part of the composite at the sample pixels, as render2d adds it: sum of
 // m_i * recoloured_i (linear light) and sum of m_i; zones: the page's zone list, j skipped.
 function othersBase(sample, zones, k = TRYON.k) {
  const acc = new Float64Array(3 * sample.n), total = new Float64Array(sample.n);
  if (!zones) return { acc, total };
  const fits = fitsOf(zones, k);
  for (let z = 0; z < zones.length && z < sample.count; z++) {
   if (z === sample.j) continue;
   for (let i = 0; i < sample.n; i++) {
    const mi = sample.mz[i * sample.count + z];
    if (mi <= 0) continue;
    const c = gamutFit(...recolourLab([sample.lab[3 * i], sample.lab[3 * i + 1], sample.lab[3 * i + 2]], zones[z].mean, zones[z].target, k, zones[z].hi, fits[z]));
    for (let q = 0; q < 3; q++) acc[3 * i + q] += mi * c[q];
    total[i] += mi;
   }
  }
  return { acc, total };
 }
 function sampleRender(sample, zone, target, fit, base, hi) {
  const out = new Float64Array(3 * sample.n), l = sample.lin;
  for (let i = 0; i < sample.n; i++) {
   const c = gamutFit(...recolourLab([sample.lab[3 * i], sample.lab[3 * i + 1], sample.lab[3 * i + 2]], zone, target, TRYON.k, hi, fit));
   const m = sample.m[i], rest = 1 - clamp((base ? base.total[i] : 0) + m), a = base ? base.acc : null;
   out.set(oklab(l[3 * i] * rest + (a ? a[3 * i] : 0) + m * c[0], l[3 * i + 1] * rest + (a ? a[3 * i + 1] : 0) + m * c[1], l[3 * i + 2] * rest + (a ? a[3 * i + 2] : 0) + m * c[2]), 3 * i);
  }
  return out;
 }
 // robust mean of the rendered sample; the trim can drop every pixel (two pixels both fall
 // outside P3..P97): then the untrimmed weighted mean; no weight at all: fallback. Never 0/0.
 function robust(out, w, fallback) {
  const n = w.length, L = new Float64Array(n), C = new Float64Array(n);
  for (let i = 0; i < n; i++) { L[i] = out[3 * i]; C[i] = Math.hypot(out[3 * i + 1], out[3 * i + 2]); }
  const lo = percentile(L, 3), hi = percentile(L, 97), cHi = percentile(C, 98);
  for (const trim of [true, false]) {
   const acc = [0, 0, 0];
   let ws = 0;
   for (let i = 0; i < n; i++) if (!trim || (L[i] >= lo && L[i] <= hi && C[i] <= cHi)) { for (let c = 0; c < 3; c++) acc[c] += out[3 * i + c] * w[i]; ws += w[i]; }
   if (ws > 0) return acc.map((v) => v / ws);
  }
  return fallback.slice();
 }
 // T_eff in [t - 0.5, t + 0.5] where miss = shown L - t crosses 0 (Illinois false position).
 // Both ends on one side: out of reach, the end with the smaller miss. Steps stay inside.
 // center: a warm search within fitWarm of it (fitWarmSteps); no crossing there: the full one.
 function solve(miss, t, center) {
  let a, b, fa, fb, steps, side = 0;
  if (center !== undefined) {
   a = Math.max(t - 0.5, center - TRYON.fitWarm); b = Math.min(t + 0.5, center + TRYON.fitWarm);
   fa = miss(a); fb = miss(b); steps = TRYON.fitWarmSteps;
   if ((fa > 0) === (fb > 0)) return solve(miss, t);
  } else {
   a = t - 0.5; b = t + 0.5; fa = miss(a); fb = miss(b); steps = TRYON.fitTSteps;
   if ((fa > 0) === (fb > 0)) return Math.abs(fa) <= Math.abs(fb) ? a : b;
  }
  for (let j = 0; j < steps; j++) {
   const d = fb - fa;
   if (Math.abs(d) < TRYON.fitEps) break;
   const c = Math.min(Math.max((a * fb - b * fa) / d, a), b), fc = miss(c);
   if (fc === 0) return c;
   if ((fc > 0) === (fb > 0)) { b = c; fb = fc; if (side === -1) fa /= 2; side = -1; } else { a = c; fa = fc; if (side === 1) fb /= 2; side = 1; }
  }
  const d = fb - fa;
  return Math.abs(d) >= TRYON.fitEps ? Math.min(Math.max((a * fb - b * fa) / d, a), b) : (a + b) / 2;
 }
 // Variant Q fit (colour.py _q_fit): source knots = P0..P100 of the zone sample's L (+ a ramp so they
 // stay increasing); target knots = target L + shape(target L) + delta, delta the shift that makes the
 // rendered robust mean equal the target L, rendered through the same sampleRender as the draw.
 function zoneFitQ(target, zone, sample, spec, zones, hi, k) {
  const n = sample.n, L0 = new Float64Array(n);
  for (let i = 0; i < n; i++) L0[i] = sample.lab[3 * i];
  let mx = -Infinity;
  const src = Q_POINTS.map((p, i) => { mx = Math.max(mx, percentile(L0, p)); return mx + i * Q_EPS; });
  const t = target[0], w = sample.m, base = othersBase(sample, zones, k), offs = shapeOffsets(spec, t);
  let delta = 0;
  for (let it = 0; it < 8; it++) {
   const tgt = offs.map((o) => t + o + delta);
   const err = t - robust(sampleRender(sample, zone, target, { src, tgt }, base, hi), w, zone)[0];
   delta += err;
   if (Math.abs(err) < 1e-10) break;
  }
  return { src, tgt: cummax(offs.map((o) => t + o + delta)), delta };
 }
 // How far a zone's fit moved in one sweep: 4-arrays by value, variant Q fits by target knots and shift.
 function fitMove(old, next) {
  if (!old !== !next) return Infinity;
  if (!old) return 0;
  if (isQ(old) !== isQ(next)) return Infinity;
  if (isQ(old)) return Math.max(Math.max(...old.tgt.map((v, q) => Math.abs(v - next.tgt[q]))), Math.abs(old.delta - next.delta));
  return Math.max(...old.map((v, q) => Math.abs(v - next[q])));
 }
 function zoneFit(target, zone, sample, k = TRYON.k, zones, hi, shape) {
  if (shape && validMean(zone) && sample && sample.n) {
   let qf = null;
   try { if (validShape(shape)) qf = zoneFitQ(target, zone, sample, shape, zones, hi, k); } catch (e) { qf = null; }
   if (qf && qNodesOk(qf)) return qf; // not Q (any failure): the old path below, as without a shape
  }
  if (!validMean(zone) || !sample || !sample.n) return null;
  const [t, ta, tb] = target, w = sample.m, L0 = new Float64Array(sample.n);
  const base = othersBase(sample, zones, k);
  for (let i = 0; i < sample.n; i++) L0[i] = sample.lab[3 * i];
  const folds = percentile(L0, 95) - percentile(L0, 5);
  let ab = [ta, tb];
  const render = (te, kk) => sampleRender(sample, zone, target, [te, kk, ...ab], base, undefined);
  const solveAt = (kk, center) => solve((x) => robust(render(x, kk), w, zone)[0] - t, t, center);
  const spread = (te, kk) => {
   const out = render(te, kk), L = new Float64Array(sample.n);
   for (let i = 0; i < sample.n; i++) L[i] = out[3 * i];
   return percentile(L, 95) - percentile(L, 5);
  };
  let kk = k, te = solveAt(kk);
  if (spread(te, kk) < TRYON.fitFolds * folds) {
   let lo = kk, hi = TRYON.fitKMax;
   for (let j = 0; j < TRYON.fitKSteps; j++) { const mid = (lo + hi) / 2; if (spread(solveAt(mid, te), mid) >= TRYON.fitFolds * folds) hi = mid; else lo = mid; }
   kk = hi; te = solveAt(kk, te);
  }
  for (let r = 0; r < TRYON.fitAbRounds; r++) {
   const got = robust(render(te, kk), w, zone);
   ab = [ab[0] + ta - got[1], ab[1] + tb - got[2]];
   te = solveAt(kk, te);
  }
  const fit = [te, kk, ab[0], ab[1]];
  return finiteFit(fit) ? fit : null;
 }
 // Every zone's fit for one tap (colour.py fit_zones): zones = [{mean, target (null: no
 // shade), hi, sample, fits?}]. A zone whose sample no other zone touches is fitted alone; the
 // others against their neighbours at the neighbours' final fits - the parameters the frame is
 // drawn with - in fitSweeps rounds until no fit moves by fitSweepTol. fits (a Map, optional)
 // caches a lone zone under its own shade, a touched one under every zone's shade.
 // One mode per zone for the whole fit (colour.py fit_zones). A zone whose Q path fails leaves Q at once (the fit
 // restarts without it, before any comparison). Any other failure recomputes every zone on the old path, bit for bit
 // as a kit without skeinShape; that run uses no per-zone cache, so no Q fit can leak into it.
 function fitZones(zones, k = TRYON.k) {
  const mode = zones.map((z) => validShape(z.shape));
  if (!mode.some(Boolean)) return fitZonesOnce(zones, k, mode);
  try {
   while (mode.some(Boolean)) {
    try { return fitZonesOnce(zones, k, mode); }
    catch (e) { if (!e || e.zoneLeftQ === undefined) throw e; mode[e.zoneLeftQ] = false; }
   }
   return fitZonesOnce(zones, k, mode);
  } catch (e) {
   return fitZonesOnce(zones.map((z) => ({ ...z, fits: undefined })), k, zones.map(() => false));
  }
 }
 function fitZonesOnce(zones, k, mode) {
  const fitOne = (j, others) => {
   const z = zones[j], fit = zoneFit(z.target, z.mean, z.sample, k, others, z.hi, mode[j] ? z.shape : undefined);
   if (mode[j] && fit && !isQ(fit)) throw { zoneLeftQ: j };
   return fit;
  };
  const fits = zones.map(() => null), key = zones.map((z) => (z.target ? z.target.join(',') : '-')).join(';');
  const drawn = () => zones.map((z, j) => ({ mean: z.mean, target: z.target || z.mean, hi: z.hi, fit: fits[j] || undefined }));
  const cache = (z, own) => (z.fits ? { has: () => z.fits.has(own ? z.target.join(',') : key), get: () => z.fits.get(own ? z.target.join(',') : key), set: (f) => z.fits.set(own ? z.target.join(',') : key, f) } : null);
  const live = zones.map((_, j) => j).filter((j) => zones[j].target);
  live.filter((j) => !(zones[j].sample && zones[j].sample.touched)).forEach((j) => {
   const z = zones[j], c = cache(z, true);
   if (c && c.has()) fits[j] = c.get();
   else { fits[j] = fitOne(j, undefined); if (c) c.set(fits[j]); }
  });
  const coupled = live.filter((j) => zones[j].sample && zones[j].sample.touched);
  if (coupled.every((j) => { const c = cache(zones[j], false); return c && c.has(); })) {
   coupled.forEach((j) => { fits[j] = cache(zones[j], false).get(); });
   return fits;
  }
  for (let r = 0; r < TRYON.fitSweeps; r++) {
   let moved = 0;
   coupled.forEach((j) => {
    const old = fits[j], next = fitOne(j, drawn());
    moved = Math.max(moved, fitMove(old, next));
    fits[j] = next;
   });
   if (moved < TRYON.fitSweepTol) break;
  }
  coupled.forEach((j) => { const c = cache(zones[j], false); if (c) c.set(fits[j]); });
  return fits;
 }
 // Each zone's [T_eff, k_eff, a, b] as both paths use it: the zone fit when the page has one,
 // else fitLightness with the target's own a, b (the behaviour before the zone fit).
 const fitsOf = (zones, k) => zones.map((z) => (finiteFit(z.fit) || isQ(z.fit) ? z.fit : [...fitLightness(z.target[0], k, z.hi, z.mean[0]), z.target[1], z.target[2]]));
 // Canvas 2D path (and the reference the shader is checked against on the stand).
 // photo: RGBA bytes; masks: RGBA bytes in ceil(zones/4) layers, zone j = layer floor(j/4),
 // channel j%4 (0..255); zones: [{mean, target, hi}] (hi = lHi, optional).
 function render2d(photo, masks, zones, k = TRYON.k) {
  const out = new Uint8ClampedArray(photo.length), fits = fitsOf(zones, k);
  for (let i = 0; i < photo.length; i += 4) {
   const r = LIN[photo[i]], g = LIN[photo[i + 1]], b = LIN[photo[i + 2]];
   let total = 0, acc = [0, 0, 0], lab = null;
   for (let j = 0; j < zones.length; j++) {
    const m = masks[Math.floor(j / 4) * photo.length + i + (j % 4)] / 255;
    if (m <= 0) continue;
    lab = lab || oklab(r, g, b);
    const o = recolourLab(lab, zones[j].mean, zones[j].target, k, zones[j].hi, fits[j]);
    const c = gamutFit(o[0], o[1], o[2]);
    acc = [acc[0] + m * c[0], acc[1] + m * c[1], acc[2] + m * c[2]];
    total += m;
   }
   const rest = 1 - clamp(total);
   out[i] = Math.round(255 * toSrgb(r * rest + acc[0]));
   out[i + 1] = Math.round(255 * toSrgb(g * rest + acc[1]));
   out[i + 2] = Math.round(255 * toSrgb(b * rest + acc[2]));
   out[i + 3] = 255;
  }
  return out;
 }
 const FRAG = `#version 300 es
precision highp float;
in vec2 uv; out vec4 color;
uniform sampler2D photo, masks, masks2; uniform int count;
uniform vec3 zoneMean[${TRYON.zones}];
uniform vec4 zoneFit[${TRYON.zones}]; // T_eff, k_eff, a, b per zone: fitsOf on the CPU, as render2d
uniform vec2 zoneLift[${TRYON.zones}]; // target L, lHi (0 = no valid lHi) per zone: the light lift (liftDev)
uniform float zoneQOn[${TRYON.zones}]; // 1 = variant Q zone (colour.py q_lab), its knots below
uniform float zoneQ[${TRYON.zones * 34}]; // per zone: 17 source knots (zone L quantiles), then 17 target knots
const float KLO = ${TRYON.kneeLo.toFixed(4)}, KHI = ${TRYON.kneeHi.toFixed(4)}, EPS = ${TRYON.chromaEps.toFixed(4)}, RMAX = ${TRYON.chromaRatioMax.toFixed(4)};
const float LMIN = ${TRYON.liftMin.toFixed(4)}, LRAMP = ${TRYON.liftRamp.toFixed(4)}, LKNEE = ${TRYON.liftKnee.toFixed(4)}, LKD = ${TRYON.liftKd.toFixed(4)};
float lin(float c) { return c <= 0.04045 ? c / 12.92 : pow((c + 0.055) / 1.055, 2.4); }
float enc(float c) { c = clamp(c, 0.0, 1.0); return c <= 0.0031308 ? 12.92 * c : 1.055 * pow(c, 1.0 / 2.4) - 0.055; }
vec3 oklab(vec3 c) {
 vec3 lms = vec3(dot(c, vec3(0.4122214708, 0.5363325363, 0.0514459929)), dot(c, vec3(0.2119034982, 0.6806995451, 0.1073969566)), dot(c, vec3(0.0883024619, 0.2817188376, 0.6299787005)));
 lms = sign(lms) * pow(abs(lms), vec3(1.0 / 3.0));
 return vec3(dot(lms, vec3(0.2104542553, 0.7936177850, -0.0040720468)), dot(lms, vec3(1.9779984951, -2.4285922050, 0.4505937099)), dot(lms, vec3(0.0259040371, 0.7827717662, -0.8086757660)));
}
vec3 linear(vec3 p) {
 vec3 lms = vec3(p.x + 0.3963377774 * p.y + 0.2158037573 * p.z, p.x - 0.1055613458 * p.y - 0.0638541728 * p.z, p.x - 0.0894841775 * p.y - 1.2914855480 * p.z);
 lms = lms * lms * lms;
 return vec3(dot(lms, vec3(4.0767416621, -3.3077115913, 0.2309699292)), dot(lms, vec3(-1.2684380046, 2.6097574011, -0.3413193965)), dot(lms, vec3(-0.0041960863, -0.7034186147, 1.7076147010)));
}
bool fits(vec3 c) { return all(greaterThanEqual(c, vec3(0.0))) && all(lessThanEqual(c, vec3(1.0))); }
vec3 gamutFit(vec3 p) {
 vec3 c = linear(p);
 if (fits(c)) return c;
 float lo = 0.0, hi = 1.0;
 for (int j = 0; j < ${TRYON.steps}; j++) { float m = 0.5 * (lo + hi); if (fits(linear(vec3(p.x, p.yz * m)))) lo = m; else hi = m; }
 return clamp(linear(vec3(p.x, p.yz * lo)), 0.0, 1.0);
}
float softL(float t, float dev, float ke) {
 float x = t + ke * dev;
 if (x < KLO) return KLO * exp((x - KLO) / KLO);
 if (x > KHI) return 1.0 - (1.0 - KHI) * exp(-(x - KHI) / (1.0 - KHI));
 return x;
}
float liftDev(float dev, float lift, float hi) {
 float r = clamp((lift - LMIN) / LRAMP, 0.0, 1.0);
 float d = dev;
 if (hi > 0.0 && d > hi) { float e = d - hi; d = hi + (1.0 - r) * e + r * LKNEE * tanh(e / LKNEE); }
 float kd = 1.0 + (LKD - 1.0) * r;
 return d < 0.0 ? d * kd : d;
}
float qmap(float x, int j) { // np.interp over the zone's knots, clamped at both ends
 int b = j * 34;
 if (x <= zoneQ[b]) return zoneQ[b + 17];
 for (int k = 0; k < 16; k++) {
  float x0 = zoneQ[b + k], x1 = zoneQ[b + k + 1];
  if (x <= x1) { float t = x1 > x0 ? (x - x0) / (x1 - x0) : 0.0; return mix(zoneQ[b + 17 + k], zoneQ[b + 18 + k], t); }
 }
 return zoneQ[b + 33];
}
float ratio(float c, float zc) {
 zc = max(zc, 1e-6);
 float raw = clamp(c / max(zc, EPS), 0.0, RMAX);
 float w = clamp((zc - EPS * 0.5) / (EPS * 1.5), 0.0, 1.0);
 w = w * w * (3.0 - 2.0 * w);
 return 1.0 + w * (raw - 1.0);
}
void main() {
 vec3 src = texture(photo, uv).rgb;
 vec3 c = vec3(lin(src.r), lin(src.g), lin(src.b));
 vec4 m = texture(masks, uv), m2 = texture(masks2, uv);
 vec3 p = oklab(c), acc = vec3(0.0);
 float total = 0.0;
 for (int j = 0; j < ${TRYON.zones}; j++) {
  if (j >= count) break;
  vec4 mz = j < 4 ? m : m2; // zone j: layer 0/1, channel j%4
  float w = mz[j % 4];
  if (w <= 0.0) continue;
  vec4 f = zoneFit[j];
  vec3 z = zoneMean[j];
  // hue as a unit vector, no atan: atan(0, 0) is undefined in GLSL (an exact grey target)
  float tc = length(f.zw);
  vec2 dir = tc > 1e-6 ? f.zw / tc : vec2(0.0);
  float C = tc * ratio(length(p.yz), length(z.yz));
  float L2;
  if (zoneQOn[j] > 0.5) L2 = qmap(p.x, j);
  else {
   float dev = p.x - z.x, tl = zoneLift[j].x;
   if (tl - z.x > LMIN) dev = liftDev(dev, tl - z.x, zoneLift[j].y);
   L2 = softL(f.x, dev, f.y);
  }
  acc += w * gamutFit(vec3(L2, C * dir));
  total += w;
 }
 vec3 o = c * (1.0 - clamp(total, 0.0, 1.0)) + acc;
 color = vec4(enc(o.r), enc(o.g), enc(o.b), 1.0);
}`;
 const VERT = '#version 300 es\nin vec2 pos; out vec2 uv;\nvoid main() { uv = vec2(pos.x + 1.0, 1.0 - pos.y) * 0.5; gl_Position = vec4(pos, 0.0, 1.0); }';
 // WebGL2 path: one draw into an offscreen canvas. Returns that canvas, or null when WebGL2 is
 // missing or fails (the caller then uses render2d). Textures come from typed arrays, so no
 // premultiplication or colour conversion touches the pixels.
 function renderGL(photo, masks, w, h, zones, k = TRYON.k) {
  try {
   const canvas = document.createElement('canvas');
   canvas.width = w; canvas.height = h;
   const gl = canvas.getContext('webgl2', { premultipliedAlpha: false, preserveDrawingBuffer: true, antialias: false });
   if (!gl || zones.length > TRYON.zones) return null;
   const shader = (type, src) => { const s = gl.createShader(type); gl.shaderSource(s, src); gl.compileShader(s); if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) throw Error(gl.getShaderInfoLog(s)); return s; };
   const prog = gl.createProgram();
   gl.attachShader(prog, shader(gl.VERTEX_SHADER, VERT)); gl.attachShader(prog, shader(gl.FRAGMENT_SHADER, FRAG));
   gl.linkProgram(prog);
   if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) throw Error(gl.getProgramInfoLog(prog));
   gl.useProgram(prog);
   gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
   gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
   const at = gl.getAttribLocation(prog, 'pos');
   gl.enableVertexAttribArray(at); gl.vertexAttribPointer(at, 2, gl.FLOAT, false, 0, 0);
   gl.pixelStorei(gl.UNPACK_ALIGNMENT, 1);
   gl.pixelStorei(gl.UNPACK_PREMULTIPLY_ALPHA_WEBGL, false);
   gl.pixelStorei(gl.UNPACK_COLORSPACE_CONVERSION_WEBGL, gl.NONE);
   const texture = (unit, data) => {
    gl.activeTexture(gl.TEXTURE0 + unit); gl.bindTexture(gl.TEXTURE_2D, gl.createTexture());
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA8, w, h, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array(data.buffer, data.byteOffset, data.length));
    for (const p of [gl.TEXTURE_MIN_FILTER, gl.TEXTURE_MAG_FILTER]) gl.texParameteri(gl.TEXTURE_2D, p, gl.NEAREST);
    for (const p of [gl.TEXTURE_WRAP_S, gl.TEXTURE_WRAP_T]) gl.texParameteri(gl.TEXTURE_2D, p, gl.CLAMP_TO_EDGE);
   };
   const layerBytes = w * h * 4;
   texture(0, photo);
   texture(1, masks.subarray(0, layerBytes));
   texture(2, masks.length > layerBytes ? masks.subarray(layerBytes) : new Uint8ClampedArray(layerBytes));
   gl.uniform1i(gl.getUniformLocation(prog, 'photo'), 0);
   gl.uniform1i(gl.getUniformLocation(prog, 'masks'), 1);
   gl.uniform1i(gl.getUniformLocation(prog, 'masks2'), 2);
   gl.uniform1i(gl.getUniformLocation(prog, 'count'), zones.length);
   const pad = (f, n) => { const a = new Float32Array(n * TRYON.zones); zones.forEach((z, j) => a.set(f(z, j), n * j)); return a; };
   const fits = fitsOf(zones, k);
   gl.uniform3fv(gl.getUniformLocation(prog, 'zoneMean'), pad((z) => z.mean, 3));
   gl.uniform4fv(gl.getUniformLocation(prog, 'zoneFit'), pad((z, j) => (isQ(z.fit) ? [0, 0, z.target[1], z.target[2]] : fits[j]), 4));
   gl.uniform1fv(gl.getUniformLocation(prog, 'zoneQOn'), pad((z) => [isQ(z.fit) ? 1 : 0], 1));
   const qKnots = new Float32Array(TRYON.zones * 34);
   zones.forEach((z, j) => { if (isQ(z.fit)) { qKnots.set(z.fit.src, 34 * j); qKnots.set(z.fit.tgt, 34 * j + 17); } });
   gl.uniform1fv(gl.getUniformLocation(prog, 'zoneQ'), qKnots);
   gl.uniform2fv(gl.getUniformLocation(prog, 'zoneLift'), pad((z) => [z.target ? z.target[0] : z.mean[0], validHi(z.hi) ? z.hi : 0], 2));
   gl.viewport(0, 0, w, h);
   gl.drawArrays(gl.TRIANGLES, 0, 3);
   if (gl.getError() !== gl.NO_ERROR || gl.isContextLost()) return null;
   return canvas;
  } catch (e) { return null; }
 }
 const hexToOklab = (hex) => (/^#[0-9a-f]{6}$/i.test(hex || '') ? oklab(...[1, 3, 5].map((i) => LIN[parseInt(hex.slice(i, i + 2), 16)])) : null);
 const oklabToHex = (lab) => '#' + gamutFit(...lab).map((v) => Math.round(255 * toSrgb(v)).toString(16).padStart(2, '0')).join('');
 return { TRYON, oklab, linear, gamutFit, softLightness, fitLightness, chromaRatio, recolourLab, zoneSample, zoneFit, fitZones, validMean, finiteFit, render2d, renderGL, validHi, hexToOklab, oklabToHex, toLinear, toSrgb, validShape, qLab, isQ };
})();

// ---------------------------------------------------------------------------
// Kit page behaviour (V109 #kit). View state only: tabs, gallery, try-on recolour, the sketch,
// the zoom sheet, and sending the form when a shade or an add-on changes. The server prices and
// checks every choice; nothing here changes what reaches the cart.
(() => {
 const root = document.querySelector('.hwk');
 if (!root) return;
 const media = root.querySelector('[data-hw-kit-media]');
 const form = root.querySelector('[data-hw-kit-form]');
 const parse = (v, d) => { try { return JSON.parse(v || ''); } catch (e) { return d; } };
 let shades = media ? parse(media.dataset.shades, []) : [];
 const tryOn = media ? parse(media.dataset.tryOn, null) : null;
 const byRole = (i) => shades[i] || {};
 const T = window.HWTryOn;
 // Shade colour: the measured mean OKLab of its skein photo when the variant has it, else the
 // option's own colour code. null when neither is known.
 const labOf = (s) => (Array.isArray(s.oklab) && s.oklab.length === 3 && s.oklab.every(Number.isFinite) ? s.oklab : T.hexToOklab(s.hex));
 const hexOf = (i, d) => (/^#[0-9a-f]{6}$/i.test(byRole(i).hex || '') ? byRole(i).hex : (labOf(byRole(i)) ? T.oklabToHex(labOf(byRole(i))) : d));

 // Large photo of a skein or of the garment in a native dialog; the link still works without it.
 const sheet = (src, alt) => {
  const d = document.createElement('dialog');
  d.className = 'hwk__sheet';
  d.innerHTML = '<form method="dialog"><button class="hwk__sheet-close" aria-label="×">×</button></form><img alt="">';
  d.querySelector('img').src = src; d.querySelector('img').alt = alt || '';
  d.addEventListener('close', () => d.remove());
  d.addEventListener('click', (e) => { if (e.target === d) d.close(); });
  document.body.appendChild(d);
  if (typeof d.showModal === 'function') d.showModal(); else window.open(src, '_blank', 'noopener');
 };
 root.addEventListener('click', (e) => {
  const a = e.target && e.target.closest ? e.target.closest('[data-hw-kit-zoom], [data-hw-kit-stage]') : null;
  if (!a || !root.contains(a)) return;
  e.preventDefault();
  sheet(a.getAttribute('href'), (a.querySelector('img') || {}).alt);
 });

 // Recalculate shades, sizes, ready pairs, needles and PDF in place via lightweight fragment POST.
 // Monotonic seq + AbortController guarantee a late slow-network response never overwrites a newer choice.
 let onShadesUpdated = () => {};
 // Set by the try-on below: paints one picker frame with a draft shade list (page state untouched).
 let previewShades = null;
 if (form) {
  const recalcUrl = form.dataset.hwKitRecalcUrl || '';
  const hideNoJs = () => { root.querySelectorAll('[data-hw-kit-nojs]').forEach((n) => { n.hidden = true; }); };
  hideNoJs();
  let seq = 0;
  let activeCtrl = null;
  let prevAddDisabled = null;
  let recalcPending = false;
  let addNavigationTimer = null;
  let addSubmitted = false;
  let restoreAddFocus = false;
  const addStatus = root.querySelector('[data-hw-kit-add-status]');
  let needsFreshTotal = false;
  let pendingMatch = false;
  let skipNextNoneChange = null;
  let pdfPrompted = !!form.querySelector('#hwk-pdf-message:not([hidden])');
  const mediaKeyEl = root.querySelector('[data-hw-kit-media-key]');
  const currentMediaKey = mediaKeyEl ? (mediaKeyEl.dataset.hwKitMediaKey || '') : '';

  const pdfBox = () => form.querySelector('input[type="checkbox"][name="pdf"]');
  const addButton = () => form.querySelector('button[name="intent"][value="add"]');
  const syncPdf = () => {
   const pdf = pdfBox();
   const add = addButton();
   const hint = form.querySelector('#hwk-pdf-hint');
   if (!pdf || !hint || !add) { pdfPrompted = false; return false; }

   const missing = !pdf.checked;
   const unavailable = add.getAttribute('aria-describedby') === 'hwk-unavailable';
   if (!missing) pdfPrompted = false;
   hint.hidden = !missing;
   if (missing && !unavailable) {
    add.setAttribute('aria-disabled', 'true');
    add.setAttribute('aria-describedby', hint.id);
   } else {
    add.removeAttribute('aria-disabled');
    if (!unavailable) add.removeAttribute('aria-describedby');
   }
   form.querySelector('#hwk-pdf-step').classList.toggle('is-pdf-prompted', pdfPrompted);
   form.querySelector('#hwk-pdf-message').hidden = !pdfPrompted;
   pdf.setAttribute('aria-describedby', pdfPrompted ? 'hwk-pdf-help hwk-pdf-message' : 'hwk-pdf-help');
   if (pdfPrompted) pdf.setAttribute('aria-invalid', 'true');
   else pdf.removeAttribute('aria-invalid');
   return missing;
  };

  const setNotifyDisabled = (disabled) => {
   const nr = root.querySelector('[data-hw-kit-notify-region]');
   if (!nr) return;
   if (disabled) nr.setAttribute('aria-busy', 'true');
   else nr.removeAttribute('aria-busy');
   nr.querySelectorAll('.hollywool-subscribe-product, button[type="submit"]').forEach((btn) => {
    btn.disabled = disabled;
   });
  };

  const setBusy = (busy) => {
   recalcPending = busy;
   form.classList.toggle('is-busy', busy);
   if (busy) form.setAttribute('aria-busy', 'true');
   else form.removeAttribute('aria-busy');
   setNotifyDisabled(busy);
   const missingPdf = syncPdf();
   const addBtn = addButton();
   if (addBtn && (busy || needsFreshTotal)) {
    if (prevAddDisabled === null) prevAddDisabled = addBtn.disabled;
    addBtn.disabled = prevAddDisabled || !missingPdf;
   } else if (addBtn && prevAddDisabled !== null) {
    addBtn.disabled = prevAddDisabled;
    prevAddDisabled = null;
   }
  };
  const applySizeToForm = (targetSize, clickedLink) => {
   let sizeInput = form.querySelector('input[name="size"]');
   if (!sizeInput) {
    sizeInput = document.createElement('input');
    sizeInput.type = 'hidden';
    sizeInput.name = 'size';
    form.appendChild(sizeInput);
   }
   sizeInput.value = targetSize;
   // Switching size invalidates the prior recipe's revision/confirmation tokens so both AJAX and
   // fallback form POST recalc cleanly against the new size without triggering stale_recipe.
   ['rev', 'seen', 'shown'].forEach((name) => {
    form.querySelectorAll('input[name="' + name + '"]').forEach((n) => n.remove());
   });
   form.querySelectorAll('a.hwk__size').forEach((a) => {
    const on = a === clickedLink;
    a.classList.toggle('is-current', on);
    if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
   });
  };
  const applyRolesToForm = (roles, clickedLink) => {
   Object.entries(roles).forEach(([k, v]) => {
    const fieldName = 'role[' + k + ']';
    const inputs = [...form.querySelectorAll('input')].filter((inp) => inp.name === fieldName);
    let matched = false;
    inputs.forEach((inp) => {
     if (inp.type === 'radio') {
      const hit = inp.value === v;
      inp.checked = hit;
      if (hit) {
       matched = true;
       applyPreviewFeedback(inp);
      }
     } else if (inp.dataset.hwKitTempRole === '1') {
      inp.remove();
     }
    });
    if (!matched) {
     const hidden = document.createElement('input');
     hidden.type = 'hidden';
     hidden.name = fieldName;
     hidden.value = v;
     hidden.dataset.hwKitTempRole = '1';
     form.appendChild(hidden);
    }
   });
   form.querySelectorAll('a.hwk__pair').forEach((a) => {
    if (a === clickedLink) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
   });
  };

  const detailsKey = (el) => {
   const role = el.closest('[data-hw-kit-role]');
   if (role && el.classList.contains('hwk__browse')) return 'browse:' + role.dataset.hwKitRole;
   if (el.classList.contains('hwk__addon-browse')) return 'addon-browse';
   if (el.classList.contains('hwk__pattern-less')) return 'pattern-less';
   if (el.classList.contains('hwk__ship')) return 'ship';
   if (el.classList.contains('hwk__returns')) return 'returns';
   if (el.classList.contains('hwk__guide')) return 'guide';
   return '';
  };
  // Keep what the buyer opened or closed: a shade list the server opens by itself (nothing chosen yet)
  // stays open after a pick and stays closed once the buyer closed it (owner 11.12).
  const captureOpenDetails = () => {
   const open = new Set();
   const closed = new Set();
   form.querySelectorAll('details').forEach((d) => {
    const k = detailsKey(d);
    if (k && d.open) open.add(k); else if (k) closed.add(k);
   });
   return { open, closed };
  };
  const restoreOpenDetails = (state) => {
   form.querySelectorAll('details').forEach((d) => {
    const k = detailsKey(d);
    if (!k) return;
    if (state.open.has(k)) d.open = true;
    else if (state.closed.has(k) && d.hasAttribute('data-hw-kit-auto-open')) d.open = false;
   });
  };
  const captureFocus = () => {
   const el = document.activeElement;
   if (!el || !form.contains(el)) return null;
   if (el.matches('input[name]')) return { kind: 'input', name: el.name, value: el.value, type: el.type };
   if (el.matches('a.hwk__size')) {
    let size = '';
    try { size = new URL(el.href, window.location.href).searchParams.get('size') || ''; } catch (err) {}
    return size ? { kind: 'size', size } : null;
   }
   if (el.matches('a.hwk__pair')) return { kind: 'pair', pair: el.dataset.hwKitPair || '' };
   if (el.matches('button[name]')) return { kind: 'button', name: el.name, value: el.value };
   if (el.matches('summary')) {
    const k = detailsKey(el.closest('details'));
    return k ? { kind: 'summary', key: k } : null;
   }
   if (el.id) return { kind: 'id', id: el.id };
   return null;
  };
  const restoreFocus = (saved) => {
   if (!saved) return;
   const active = document.activeElement;
   if (active && active !== document.body && active !== document.documentElement && !form.contains(active)) return;
   let target = null;
   if (saved.kind === 'input') {
    target = [...form.querySelectorAll('input')].find((i) => i.name === saved.name && (saved.type === 'checkbox' || i.value === saved.value));
   } else if (saved.kind === 'size') {
    target = [...form.querySelectorAll('a.hwk__size')].find((a) => {
     try { return (new URL(a.href, window.location.href).searchParams.get('size') || '') === saved.size; } catch (err) { return false; }
    });
   } else if (saved.kind === 'pair') {
    target = [...form.querySelectorAll('a.hwk__pair')].find((a) => (a.dataset.hwKitPair || '') === saved.pair);
   } else if (saved.kind === 'button') {
    target = [...form.querySelectorAll('button')].find((b) => b.name === saved.name && b.value === saved.value);
    if (!target && saved.name === 'intent' && saved.value === 'match') {
     target = form.querySelector('.hwk__addon-browse[open] input[type="radio"]:checked:not(:disabled)')
      || form.querySelector('.hwk__addon-browse summary')
      || form.querySelector('button[name="intent"][value="add"]:not(:disabled)');
    }
   } else if (saved.kind === 'summary') {
    const det = [...form.querySelectorAll('details')].find((d) => detailsKey(d) === saved.key);
    target = det ? det.querySelector('summary') : null;
   } else if (saved.kind === 'id') {
    target = document.getElementById(saved.id);
   }
   // The shade list closes after the first choice: focus its summary, not a radio inside it.
   const closed = target && target.closest('details:not([open])');
   if (closed && target.tagName !== 'SUMMARY') target = closed.querySelector('summary');
   if (target && !target.disabled && !target.hidden && typeof target.focus === 'function') {
    target.focus({ preventScroll: true });
   }
  };
  const disabledCheckedRoles = () => [...form.querySelectorAll('input[type="radio"]:checked:disabled')]
   .filter((inp) => inp.name.startsWith('role['));
  const syncUrl = (targetForm) => {
   const f = targetForm || form;
   const pdfBox = f.querySelector('input[type="checkbox"][name="pdf"]');
   let pageUrl;
   try { pageUrl = new URL(window.location.href); } catch (err) { return; }
   const extra = new URLSearchParams();
   pageUrl.searchParams.forEach((val, key) => {
    if (key === 'size' || key === 'pdf' || (key.startsWith('role[') && key.endsWith(']'))) return;
    extra.append(key, val);
   });
   const params = new URLSearchParams();
   const sizeInp = f.querySelector('input[name="size"]');
   const sizeVal = sizeInp ? String(sizeInp.value || '').trim() : '';
   if (sizeVal) params.set('size', sizeVal);
   const roleOrder = [];
   f.querySelectorAll('[data-hw-kit-role]').forEach((el) => {
    const key = el.dataset.hwKitRole || '';
    if (key && !roleOrder.includes(key)) roleOrder.push(key);
   });
   const roleValue = (fieldName) => {
    const checked = f.querySelector('input[type="radio"][name="' + fieldName + '"]:checked');
    if (checked) return String(checked.value || '').trim();
    const hidden = f.querySelector('input[name="' + fieldName + '"][data-hw-kit-temp-role="1"]');
    return hidden ? String(hidden.value || '').trim() : '';
   };
   roleOrder.forEach((key) => {
    const fieldName = 'role[' + key + ']';
    const val = roleValue(fieldName);
    if (val) params.set(fieldName, val);
   });
   if (pdfBox && pdfBox.checked) params.set('pdf', pdfBox.value || '1');
   extra.forEach((val, key) => params.append(key, val));
   const search = params.toString();
   const next = pageUrl.pathname + (search ? '?' + search : '') + pageUrl.hash;
   const cur = pageUrl.pathname + pageUrl.search + pageUrl.hash;
   if (next !== cur) history.replaceState(null, '', next);
  };
  const collectFormData = (intent) => {
   const data = new FormData(form);
   // Preserve a shade that is checked+disabled on a larger out-of-stock size so switching to a
   // smaller available size keeps the shopper's shade instead of silently dropping it.
   disabledCheckedRoles().forEach((inp) => {
    if (!data.has(inp.name)) data.set(inp.name, inp.value);
   });
   data.delete('intent');
   data.set('intent', intent || 'recalc');
   return data;
  };
  const syncMediaFromFragment = (doc) => {
   const sync = doc.querySelector('[data-hw-kit-shades-sync]');
   if (!sync) return;
   shades = parse(sync.dataset.shades, shades);
   if (media) media.dataset.shades = sync.dataset.shades || '[]';
   const caption = sync.dataset.caption || '';
   const vars = sync.dataset.shadeVars || '';
   root.querySelectorAll('[data-hw-kit-shade-caption], [data-hw-kit-sample] p, [data-hw-kit-sketch-caption]').forEach((n) => {
    n.textContent = caption || n.dataset.emptyCaption || '';
   });
   root.querySelectorAll('[data-hw-kit-scheme]').forEach((el) => {
    if (vars) el.setAttribute('style', vars); else el.removeAttribute('style');
    const st = el.querySelector('figcaption strong');
    if (st) st.textContent = caption || st.dataset.emptyCaption || '';
   });
   onShadesUpdated();
  };
  const fallbackSubmit = (intent) => {
   const effectiveIntent = (intent === 'match' || pendingMatch) ? 'match' : (intent || 'recalc');
   pendingMatch = false;
   form.querySelectorAll('input[data-hw-kit-temp-intent]').forEach((n) => n.remove());
   const existing = new FormData(form);
   disabledCheckedRoles().forEach((inp) => {
    if (!existing.has(inp.name)) {
     const hidden = document.createElement('input');
     hidden.type = 'hidden'; hidden.name = inp.name; hidden.value = inp.value;
     hidden.dataset.hwKitTempRole = '1';
     form.appendChild(hidden);
    }
   });
   const submit = document.createElement('input');
   submit.type = 'hidden'; submit.name = 'intent'; submit.value = effectiveIntent;
   submit.dataset.hwKitTempIntent = '1';
   form.appendChild(submit);
   fallbackNavigating = true;
   setBusy(true);
   form.submit();
  };
  const applyPreviewFeedback = (target) => {
   if (!(target instanceof HTMLInputElement) || !target.name.startsWith('role[')) return;
   const roleEl = target.closest('[data-hw-kit-role]');
   const chosenStrong = roleEl && roleEl.querySelector('.hwk__chosen-name strong');
   const optName = target.closest('label') && target.closest('label').querySelector('.hwk__variant, .hwk__name');
   if (chosenStrong && optName) chosenStrong.textContent = optName.textContent.trim();
  };
  const runRecalc = (intent, fallbackFn) => {
   if (addNavigationTimer !== null) return;
   const effectiveIntent = (intent === 'match' || pendingMatch) ? 'match' : (intent || 'recalc');
   if (effectiveIntent === 'match') pendingMatch = true;
   if (!recalcUrl || typeof window.fetch !== 'function') { fallbackFn(effectiveIntent); return; }
   const mySeq = ++seq;
   if (activeCtrl) activeCtrl.abort();
   const ctrl = new AbortController();
   activeCtrl = ctrl;
   setBusy(true);

   const data = collectFormData(effectiveIntent);

   fetch(recalcUrl, {
    method: 'POST',
    body: data,
    signal: ctrl.signal,
    credentials: 'same-origin',
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
   }).then((r) => {
    if (!r.ok) throw Error('kit recalc ' + r.status);
    return r.text();
   }).then((html) => {
    if (mySeq !== seq || ctrl.signal.aborted) return;
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const nextForm = doc.querySelector('[data-hw-kit-form]');
    if (!nextForm) throw Error('missing kit form in recalc fragment');
    const sync = doc.querySelector('[data-hw-kit-shades-sync]');
    // If the new size points to a different PDF/gallery/try-on/schematic identity, fall back to a
    // full-page POST so the media column and Fit tab render cleanly from the server.
    if (mediaKeyEl && sync && sync.dataset.mediaKey !== undefined && sync.dataset.mediaKey !== currentMediaKey) {
     if (activeCtrl === ctrl) activeCtrl = null;
     setBusy(false);
     fallbackFn(effectiveIntent);
     return;
    }
    const openDetails = captureOpenDetails();
    const savedFocus = captureFocus();
    const prevScrollX = window.scrollX;
    const prevScrollY = window.scrollY;
    const prevHeight = form.getBoundingClientRect().height;
    if (prevHeight > 0) form.style.minHeight = prevHeight + 'px';
    const loadedImgs = new Map();
    form.querySelectorAll('img[src]').forEach((im) => {
     if (!im.complete || !im.naturalWidth) return;
     const src = im.getAttribute('src');
     if (!src) return;
     const list = loadedImgs.get(src);
     if (list) list.push(im); else loadedImgs.set(src, [im]);
    });
    const curErr = root.querySelector('[data-hw-kit-error-region]');
    const nextErr = doc.querySelector('[data-hw-kit-error-region]');
    if (curErr && nextErr) curErr.innerHTML = nextErr.innerHTML;
    const curNotify = root.querySelector('[data-hw-kit-notify-region]');
    const nextNotify = doc.querySelector('[data-hw-kit-notify-region]');
    if (curNotify && nextNotify) {
     curNotify.innerHTML = nextNotify.innerHTML;
     curNotify.removeAttribute('aria-busy');
     currentNotifyTargetId = getNotifyProductId(curNotify);
    } else if (curNotify) {
     setNotifyDisabled(false);
    }
    form.innerHTML = nextForm.innerHTML;
    if (loadedImgs.size) {
     form.querySelectorAll('img[src]').forEach((im) => {
      const list = loadedImgs.get(im.getAttribute('src'));
      if (!list || !list.length) return;
      const cached = list.shift();
      [...cached.attributes].forEach((a) => {
       if (a.name !== 'src' && !im.hasAttribute(a.name)) cached.removeAttribute(a.name);
      });
      [...im.attributes].forEach((a) => {
       if (a.name !== 'src' && cached.getAttribute(a.name) !== a.value) cached.setAttribute(a.name, a.value);
      });
      im.replaceWith(cached);
     });
    }
    syncPdf();
    restoreOpenDetails(openDetails);
    restoreFocus(savedFocus);
    hideNoJs();
    syncMediaFromFragment(doc);
    if (window.scrollY !== prevScrollY || window.scrollX !== prevScrollX) {
     window.scrollTo(prevScrollX, prevScrollY);
    }
    requestAnimationFrame(() => { form.style.minHeight = ''; });
    recalcPending = false;
    needsFreshTotal = false;
    pendingMatch = false;
    prevAddDisabled = null;
    form.classList.remove('is-busy');
    form.removeAttribute('aria-busy');
    syncUrl(form);
    if (activeCtrl === ctrl) activeCtrl = null;
   }).catch((err) => {
    if (mySeq !== seq || ctrl.signal.aborted || (err && err.name === 'AbortError')) return;
    if (activeCtrl === ctrl) activeCtrl = null;
    fallbackFn(effectiveIntent);
   });
  };

  const getNotifyProductId = (el) => {
   const inp = el && el.querySelector ? el.querySelector('input[name="productId"]') : null;
   return inp ? String(inp.value || '').trim() : '';
  };
  let fallbackNavigating = false;

  // Delegated submit handler for [data-hollywool-product-subscription] inside the AJAX-refreshed
  // notify-me region so replaced forms submit via fetch instead of a full-page POST.
  const notifyRegion = root.querySelector('[data-hw-kit-notify-region]');
  let currentNotifyTargetId = notifyRegion ? getNotifyProductId(notifyRegion) : '';
  // The back-in-stock form posted by fetch: the kit notify block and the colour picker's copy.
  const sendSubscription = (subForm) => {
   const button = subForm.querySelector('.hollywool-subscribe-product');
   const message = subForm.querySelector('[data-hollywool-product-subscription-message]');
   const origLabel = button ? button.textContent : '';
   let saved = false;
   if (button) button.disabled = true;
   if (message) {
    message.classList.remove('is-success');
    message.textContent = '';
   }
   fetch(subForm.action, {
    method: 'POST',
    credentials: 'same-origin',
    body: new FormData(subForm),
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
   })
    .then((res) => res.json().catch(() => ({ success: false })).then((p) => {
     if (!res.ok || !p || !p.success) throw p;
     return p;
    }))
    .then((p) => {
     saved = true;
     if (message) {
      message.classList.add('is-success');
      if (typeof p.message === 'string') message.textContent = p.message;
     }
     subForm.querySelectorAll('input, button').forEach((c) => { c.disabled = true; });
    })
    .catch((p) => {
     // The server's own refusal text when it sent one; else (network error, not JSON) the
     // generic "could not save" line from the form, never silence.
     if (!message) return;
     const own = p && typeof p === 'object' && p.success === false && typeof p.message === 'string' ? p.message : '';
     message.textContent = own || subForm.dataset.saveFailed || '';
    })
    .finally(() => {
     if (button && !saved) {
      button.disabled = false;
      button.textContent = origLabel;
     }
    });
  };
  if (notifyRegion) {
   // Capture-phase guard on document: runs before HollywoolPerf's direct submit listener and
   // blocks stale submits while a recalc/fallback is in flight or when the form's variant
   // does not match the current notify target.
   document.addEventListener('submit', (e) => {
    const subForm = e.target && e.target.closest ? e.target.closest('[data-hollywool-product-subscription]') : null;
    if (!subForm || !notifyRegion.contains(subForm)) return;
    const formTargetId = getNotifyProductId(subForm);
    if (recalcPending || fallbackNavigating || activeCtrl !== null || form.classList.contains('is-busy') || !currentNotifyTargetId || formTargetId !== currentNotifyTargetId) {
     e.preventDefault();
     e.stopImmediatePropagation();
    }
   }, true);

   notifyRegion.addEventListener('submit', (e) => {
    const subForm = e.target && e.target.closest ? e.target.closest('[data-hollywool-product-subscription]') : null;
    if (!subForm || !notifyRegion.contains(subForm)) return;
    if (subForm.dataset.hollywoolDetailSubscriptionBound === '1') return;
    e.preventDefault();
    e.stopPropagation();
    if (recalcPending || activeCtrl !== null || form.classList.contains('is-busy')) return;
    sendSubscription(subForm);
   });
  }

  form.addEventListener('change', (e) => {
   const t = e.target;
   if (!(t instanceof HTMLInputElement) || !(t.name.startsWith('role[') || t.name === 'pdf' || t.name === 'patternPoints')) return;
   if (t === skipNextNoneChange) {
    skipNextNoneChange = null;
    return;
   }
   skipNextNoneChange = null;
   if (t.name.startsWith('role[')) {
    [...form.querySelectorAll('input[data-hw-kit-temp-role="1"]')].filter((n) => n.name === t.name).forEach((n) => n.remove());
    // An explicit manual "None" choice cancels any in-flight "Match needles" so it is never re-filled.
    if (t.value === '') pendingMatch = false;
   }
   applyPreviewFeedback(t);
   runRecalc('recalc', (eff) => fallbackSubmit(eff));
  });

  form.addEventListener('click', (e) => {
   const el = e.target && e.target.closest ? e.target.closest('a.hwk__pair, a.hwk__size, button[name="intent"][value="match"]') : null;
   if (el && addNavigationTimer !== null) {
    e.preventDefault();
    return;
   }
   const noneInp = e.target && e.target.closest ? e.target.closest('input[type="radio"][value=""]') : null;
   if (noneInp && form.contains(noneInp) && noneInp.name.startsWith('role[') && pendingMatch) {
    pendingMatch = false;
    skipNextNoneChange = noneInp;
    // Clear on a macrotask (not microtask) so a browser-dispatched change event from the same
    // radio activation is still deduplicated even when microtasks flush between click and change.
    window.setTimeout(() => { if (skipNextNoneChange === noneInp) skipNextNoneChange = null; }, 0);
    runRecalc('recalc', (eff) => fallbackSubmit(eff));
    return;
   }
   if (!el || !form.contains(el)) return;
   if (el.matches('button[name="intent"][value="match"]')) {
    e.preventDefault();
    runRecalc('match', (eff) => fallbackSubmit(eff));
    return;
   }
   if (el.matches('a.hwk__pair')) {
    const roles = parse(el.dataset.hwKitPair, null);
    if (!roles) return;
    e.preventDefault();
    applyRolesToForm(roles, el);
    runRecalc('recalc', (eff) => fallbackSubmit(eff));
    return;
   }
   if (el.matches('a.hwk__size')) {
    if (el.classList.contains('is-current')) { e.preventDefault(); return; }
    let targetSize = '';
    try { targetSize = new URL(el.href, window.location.href).searchParams.get('size') || ''; } catch (err) {}
    if (!targetSize) return;
    e.preventDefault();
    applySizeToForm(targetSize, el);
    runRecalc('recalc', (eff) => fallbackSubmit(eff));
   }
  });

  // Colour picker (owner 13.12): with two or more required yarn roles the role lists are folded
  // into one row (template + kit-page.css, no work at load) and this <dialog>, built on the first
  // tap: a tab per yarn, the main colour first, then the roles of one yarn as numbered places.
  // The dialog only edits a draft; "Done" sets the same role[...] radios and sends one
  // recalculation, like a ready pair. Cancel drops the draft. A shade fills one place per tab.
  // A disabled radio is a shade without enough skeins for that role; shades enough for no role
  // of a tab sit last, greyed out, and offer the kit's back-in-stock form (only at zero stock).
  const hexOk = (h) => /^#[0-9a-f]{6}$/i.test(h || '');
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text) n.textContent = text; return n; };
  let pickerSvgCopy = 0;
  const pickerIdRefs = new Set(['aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-activedescendant', 'aria-details', 'aria-errormessage', 'aria-flowto', 'for']);
  const clonePickerView = (source) => {
   const clone = source.cloneNode(true);
   const nodes = [clone, ...clone.querySelectorAll('*')];
   const svgIds = nodes.filter((n) => n.id && n.closest('svg'));
   if (!svgIds.length) return clone;

   // A hidden source SVG still owns its IDs in this document.
   let suffix;
   do { suffix = '-hwk-picker-' + (++pickerSvgCopy); }
   while (svgIds.some((n) => document.getElementById(n.id + suffix)));
   const ids = new Map(svgIds.map((n) => [n.id, n.id + suffix]));
   svgIds.forEach((n) => { n.id = ids.get(n.id); });
   nodes.forEach((n) => {
    for (const attr of n.attributes) {
     const value = attr.value;
     if (pickerIdRefs.has(attr.localName)) {
      // ID-list attributes (aria-labelledby etc.) must follow the renamed <title>/<desc>.
      const next = value.split(/\s+/).map((t) => ids.get(t) || t).join(' ');
      if (next !== value) attr.value = next;
      continue;
     }
     const target = attr.localName === 'href' && value.startsWith('#') && ids.get(value.slice(1));
     const next = target ? '#' + target : value.replace(/url\(\s*(['"]?)#([^\s'"()]+)\1\s*\)/gi,
      (match, quote, id) => ids.has(id) ? 'url(' + quote + '#' + ids.get(id) + quote + ')' : match);
     if (next !== value) attr.value = next;
    }
   });
   return clone;
  };
  const openPicker = (opener) => {
   const box = form.querySelector('[data-hw-kit-picker]');
   if (!box || root.querySelector('dialog.hwk__picker')) return;
   const S = box.dataset;
   const yarnSets = [...form.querySelectorAll('.colours fieldset[data-hw-kit-role]')];
   const pickSets = [...form.querySelectorAll('fieldset[data-hw-kit-pick]')];
   // The main colour has the first tab whatever the recipe order; no main role: the first role.
   const hasMain = pickSets.some((fs) => fs.dataset.hwKitRole === 'main');
   const roles = pickSets.map((fs, i) => ({
    key: fs.dataset.hwKitRole, group: (hasMain ? fs.dataset.hwKitRole === 'main' : i === 0) ? '#first' : fs.dataset.hwKitPick, label: fs.dataset.label || fs.dataset.hwKitRole,
    qtyLabel: fs.dataset.qtyLabel || '', zone: yarnSets.indexOf(fs) + 1,
    radios: [...fs.querySelectorAll('input[type="radio"]')].filter((r) => r.value),
   }));
   const shadeOf = {};
   roles.forEach((r) => r.radios.forEach((inp) => {
    if (shadeOf[inp.value]) return;
    const label = inp.closest('label');
    const name = label && label.querySelector('.hwk__name');
    const img = label && label.querySelector('img');
    const ok = parse(inp.dataset.oklab, null);
    shadeOf[inp.value] = {
     hex: hexOk(inp.dataset.hex) ? inp.dataset.hex : '', oklab: Array.isArray(ok) ? ok : null,
     name: name ? name.textContent.trim() : inp.value, thumb: img ? img.getAttribute('src') : '', notify: parse(inp.dataset.notify, null),
    };
   }));
   // The draft starts from the form as it is, a shade that ran short included (its place shows
   // a warning; only the buyer's tap on that place clears it, Codex 13.12 round 5).
   // One shade, one place across every tab (owner 13.12, tundra): a page that came with the same
   // shade twice keeps it on the main place (or the first) and the draft drops the repeat, so
   // «Готово» recalculates without it.
   const draft = {};
   const start = {};
   [...roles].sort((a, b) => (b.group === '#first') - (a.group === '#first')).forEach((r) => {
    const c = r.radios.find((x) => x.checked);
    start[r.key] = c ? c.value : '';
    draft[r.key] = c && !Object.values(draft).includes(c.value) ? c.value : '';
   });
   const tabs = [];
   roles.forEach((r) => {
    let t = tabs.find((x) => x.group === r.group);
    if (!t) { t = { group: r.group, roles: [], armed: null }; tabs.push(t); }
    t.roles.push(r);
   });
   tabs.sort((a, b) => (b.group === '#first') - (a.group === '#first'));
   const usable = (r, v) => r.radios.some((x) => x.value === v && !x.disabled);
   tabs.forEach((t, i) => {
    // Owner 13.12: a tab is named by what it holds, never by a numbered role («Contrast colour 1»):
    // a held strand gets the short name (its role label stays in the tooltip), another tab the
    // contrast name by its count of places. Numbers belong to the places.
    const held = t.roles[0].group.startsWith('held-');
    t.full = held ? t.roles[0].label : '';
    t.label = i === 0 && t.roles[0].key === 'main' ? S.mainTab : (held ? S.heldTab : (t.roles.length > 1 ? S.contrastTab : S.contrastOne)) || t.roles[0].label.replace(/\s*\d+$/, ''); // a cached page of the older template has neither name: the role's, without its place number
    const ids = [];
    t.roles.forEach((r) => r.radios.forEach((inp) => { if (!ids.includes(inp.value)) ids.push(inp.value); }));
    // Availability is the stock's, not the draft's: a shade enough for no place of the tab.
    t.low = ids.filter((v) => !t.roles.some((r) => usable(r, v)));
    t.top = ids.filter((v) => !t.low.includes(v));
   });
   // Role r can take shade v: enough skeins for r, and no other place of the tab holds v.
   // One shade fills one place only (owner 13.12, by design): the same shade in two places of
   // a tab would be one colour bought twice under two roles, so the second tap does not take it.
   // A place of another tab that holds v (the same shade is the same variant in both lists).
   const takenBy = (t, v) => roles.find((o) => !t.roles.includes(o) && draft[o.key] === v) || null;
   const fits = (t, r, v) => usable(r, v) && !t.roles.some((o) => o !== r && draft[o.key] === v) && !takenBy(t, v);
   const targetOf = (t) => (t.armed && !draft[t.armed.key] ? t.armed : t.roles.find((r) => !draft[r.key]) || null);

   const d = el('dialog', 'hwk__picker');
   d.setAttribute('aria-labelledby', 'hwk-picker-title');
   const wrap = el('div', 'hwk__picker-flex');
   const top = el('div', 'hwk__picker-top');
   const title = el('strong', 'hwk__picker-title', S.title);
   title.id = 'hwk-picker-title';
   const closeBtn = el('button', 'hwk__picker-close', '×');
   closeBtn.type = 'button'; closeBtn.setAttribute('aria-label', S.close);
   top.append(title, closeBtn);
   wrap.appendChild(top);

   // Preview: copies of the page's try-on frame and sketch, recoloured with the draft. The copy
   // is no [data-hw-kit-fit], so the page's own painting (and its «original» switch) skips it.
   // No try-on: the kit's stage photo as it is. Sketch: the garment sketch, else the schematic.
   const fitSrc = previewShades ? root.querySelector('#hwk-view-fit [data-hw-kit-fit]') : null;
   const stagePhoto = fitSrc ? null : root.querySelector('img.hwk__photo');
   const schemeSrc = root.querySelector('[data-hw-kit-scheme^="sketch-"]') || root.querySelector('[data-hw-kit-scheme]');
   const views = [];
   let fitView = null;
   if (fitSrc) {
    fitView = clonePickerView(fitSrc);
    fitView.removeAttribute('data-hw-kit-fit'); fitView.setAttribute('data-hw-kit-draft', '');
    fitView.dataset.mode = 'original'; delete fitView.dataset.hwKitPaintedKey; fitView.setAttribute('aria-busy', 'false');
    // Its photo may fail before the dialog is in the page (root's error listener misses it).
    fitView.querySelectorAll('img').forEach((im) => { im.addEventListener('error', () => fitFallback(im), { once: true }); im.loading = 'eager'; });
    views.push({ label: S.photo, node: fitView });
   } else if (stagePhoto) {
    const f = el('figure', 'hwk__picker-photo');
    const im = stagePhoto.cloneNode(false);
    im.removeAttribute('fetchpriority'); im.removeAttribute('id'); im.loading = 'eager';
    f.appendChild(im);
    views.push({ label: S.original, node: f });
   }
   let sketch = null;
   if (schemeSrc) {
    sketch = clonePickerView(schemeSrc);
    sketch.removeAttribute('data-hw-kit-scheme');
    sketch.classList.add('hwk__picker-sketch');
    sketch.querySelectorAll('figcaption').forEach((n) => n.remove());
    views.push({ label: S.sketch, node: sketch });
   }
   if (views.length) {
    const preview = el('div', 'hwk__picker-preview');
    const stage = el('div', 'hwk__picker-stage');
    views.forEach((v, i) => { v.node.hidden = i > 0; stage.appendChild(v.node); });
    if (views.length > 1) {
     const sw = el('div', 'hwk__picker-views');
     sw.setAttribute('role', 'group');
     views.forEach((v, i) => {
      const b = el('button', '', v.label); b.type = 'button'; b.setAttribute('aria-pressed', String(i === 0));
      b.addEventListener('click', () => {
       views.forEach((x, j) => { x.node.hidden = j !== i; sw.children[j].setAttribute('aria-pressed', String(j === i)); });
       paintPreview();
      });
      sw.appendChild(b);
     });
     preview.appendChild(sw);
    }
    preview.appendChild(stage);
    wrap.appendChild(preview);
    wrap.classList.add('has-preview');
   }
   // Places of the open tab as one line of round chips (owner 13.12, second look): number and
   // colour; role and skeins in the chip's label and its tooltip. Docked on the photo's lower
   // edge, or above the tabs when there is no photo.
   const dock = el('div', 'hwk__picker-dock');
   const strip = el('ol', 'hwk__picker-slots');
   dock.appendChild(strip);
   if (views.length) wrap.querySelector('.hwk__picker-preview').appendChild(dock);
   else wrap.appendChild(dock);

   const tabRow = el('div', 'hwk__picker-tabrow');
   const tabBar = el('div', 'hwk__picker-tabs');
   tabBar.setAttribute('role', 'tablist');
   // The «how it works» line lives behind an «i» next to the tabs, shown in the shared tooltip.
   const info = el('button', 'hwk__picker-info', 'i');
   info.type = 'button'; info.setAttribute('aria-label', S.howTo || S.slotsHint);
   info.setAttribute('aria-expanded', 'false'); info.setAttribute('aria-controls', 'hwk-picker-tip');
   tabRow.append(tabBar, info);
   const tip = el('div', 'hwk__picker-tip');
   tip.id = 'hwk-picker-tip'; tip.setAttribute('role', 'tooltip'); tip.hidden = true;
   const body = el('div', 'hwk__picker-body');
   const status = el('p', 'hwk__picker-status');
   status.setAttribute('role', 'status');
   const notify = el('div', 'hwk__picker-notify');
   notify.hidden = true;
   let current = 0;
   tabs.forEach((t, i) => {
    const b = el('button', 'hwk__picker-tab', t.label);
    b.type = 'button'; b.id = 'hwk-picker-tab-' + i;
    b.setAttribute('role', 'tab'); b.setAttribute('aria-controls', 'hwk-picker-panel-' + i);
    if (t.full) { b.title = t.full; b.setAttribute('aria-label', t.full); }
    b.addEventListener('click', () => show(i));
    t.tab = b; tabBar.appendChild(b);
    const panel = el('div', 'hwk__picker-panel');
    panel.id = 'hwk-picker-panel-' + i; panel.setAttribute('role', 'tabpanel'); panel.setAttribute('aria-labelledby', b.id);
    t.grid = el('div', 'hwk__picker-grid');
    t.grid.setAttribute('role', 'group'); t.grid.setAttribute('aria-label', t.label);
    panel.appendChild(t.grid);
    if (t.low.length) {
     panel.appendChild(el('p', 'hwk__picker-low', S.low));
     t.lowGrid = el('div', 'hwk__picker-grid');
     t.lowGrid.setAttribute('role', 'group'); t.lowGrid.setAttribute('aria-label', S.low);
     panel.appendChild(t.lowGrid);
    }
    t.panel = panel; body.appendChild(panel);
   });
   body.appendChild(notify);
   tabBar.addEventListener('keydown', (e) => {
    const step = e.key === 'ArrowRight' ? 1 : (e.key === 'ArrowLeft' ? -1 : 0);
    if (!step) return;
    e.preventDefault();
    show((current + step + tabs.length) % tabs.length);
    tabs[current].tab.focus();
   });
   wrap.append(tabRow, body, status);
   const foot = el('div', 'hwk__picker-foot');
   const cancelBtn = el('button', 'btn btn-outline-secondary hwk__picker-cancel', S.cancel);
   const doneBtn = el('button', 'btn btn-primary hwk__picker-done', S.done);
   cancelBtn.type = 'button'; doneBtn.type = 'button';
   foot.append(cancelBtn, doneBtn);
   wrap.appendChild(foot);
   d.append(wrap, tip);
   // One tooltip at a time, above its button when there is room (over the photo), else below;
   // it is an overlay, kept inside the dialog. Its text is also the button's label or
   // aria-describedby, so a screen reader does not need it.
   let tipFor = null;
   // Hover: the tooltip stays while the pointer travels from the chip onto it.
   let hideTimer = 0;
   const hideSoon = () => { clearTimeout(hideTimer); hideTimer = setTimeout(hideTip, 250); };
   tip.addEventListener('mouseenter', () => clearTimeout(hideTimer));
   tip.addEventListener('mouseleave', () => { if (tipFor && document.activeElement !== tipFor) hideSoon(); });
   const hideTip = () => {
    clearTimeout(hideTimer);
    tip.hidden = true;
    if (tipFor) tipFor.removeAttribute('aria-describedby');
    info.setAttribute('aria-expanded', 'false');
    tipFor = null;
   };
   const showTip = (anchor, text) => {
    clearTimeout(hideTimer);
    if (tipFor && tipFor !== anchor) hideTip();
    tip.textContent = text; tip.hidden = false; tipFor = anchor;
    anchor.setAttribute('aria-describedby', tip.id);
    if (anchor === info) info.setAttribute('aria-expanded', 'true');
    const a = anchor.getBoundingClientRect(), box = d.getBoundingClientRect();
    const w = tip.offsetWidth, h = tip.offsetHeight;
    let top = a.top - h - 8;
    if (top < box.top + 8) top = a.bottom + 8;
    tip.style.top = Math.round(top) + 'px';
    tip.style.left = Math.round(Math.min(Math.max(a.left + a.width / 2 - w / 2, box.left + 8), box.right - 8 - w)) + 'px';
   };
   info.addEventListener('click', () => (tipFor === info ? hideTip() : showTip(info, S.slotsHint)));
   info.addEventListener('blur', () => { if (tipFor === info) hideTip(); });
   d.addEventListener('click', (e) => { if (tipFor && !tipFor.contains(e.target) && !tip.contains(e.target)) hideTip(); }, true);

   const draftShades = () => shades.filter((s) => !roles.some((r) => r.key === s.role)).concat(roles.filter((r) => draft[r.key]).map((r) => {
    const s = shadeOf[draft[r.key]];
    return { role: r.key, number: '', name: s.name, hex: s.hex || null, oklab: s.oklab };
   }));
   const paintPreview = () => {
    if (sketch) roles.forEach((r) => {
     const s = draft[r.key] ? shadeOf[draft[r.key]] : null;
     if (r.zone > 0 && s && s.hex) sketch.style.setProperty('--hws-shade-' + r.zone, s.hex);
     else if (r.zone > 0) sketch.style.removeProperty('--hws-shade-' + r.zone);
    });
    if (fitView && !fitView.hidden) previewShades(fitView, draftShades());
   };
   const swatch = (s) => {
    const sw = el('span', 'hwk__picker-swatch');
    if (s && s.hex) sw.style.background = s.hex;
    if (s && s.thumb) { const im = el('img'); im.src = s.thumb; im.alt = ''; im.width = 56; im.height = 56; im.loading = 'lazy'; sw.appendChild(im); }
    return sw;
   };
   const tile = (t, v, low, target) => {
    const s = shadeOf[v];
    const holders = t.roles.map((r, n) => (draft[r.key] === v ? n + 1 : 0)).filter(Boolean);
    const other = !low && takenBy(t, v); // a short shade is never a choice here: it keeps its own line
    const b = el('button', 'hwk__picker-tile' + (low ? ' is-low' : '') + (other ? ' is-taken' : ''));
    b.type = 'button'; b.dataset.id = v;
    b.setAttribute('aria-pressed', String(holders.length > 0));
    // Taken in another tab: marked and refused, but tappable for the hint that says where.
    if (other) {
     const where = S.taken.replace('%role%', other.label);
     b.setAttribute('aria-disabled', 'true');
     b.setAttribute('aria-label', s.name + '. ' + where);
     b.append(swatch(s), el('span', 'hwk__picker-name', s.name), el('span', 'hwk__picker-badge', '✓'));
     b.lastChild.setAttribute('aria-hidden', 'true');
     b.addEventListener('click', () => { notify.hidden = true; status.textContent = where; });
     return b;
    }
    // A short shade stays tappable (it opens the back-in-stock form, its group is labelled
    // "not enough in stock") but is never a choice.
    if (!low) b.disabled = !holders.length && target !== null && !fits(t, target, v);
    b.append(swatch(s), el('span', 'hwk__picker-name', s.name));
    if (t.roles.length > 1 && holders.length) {
     const badge = el('span', 'hwk__picker-badge', holders.join(' '));
     badge.setAttribute('aria-hidden', 'true');
     b.appendChild(badge);
    }
    b.addEventListener('click', () => (low ? showNotify(v) : pickTile(t, v)));
    return b;
   };
   // Tiles and places are rebuilt on every change; the keyboard keeps its place (focusSel).
   const render = (focusSel) => {
    hideTip();
    tabs.forEach((t, i) => {
     const on = i === current;
     t.tab.setAttribute('aria-selected', String(on)); t.tab.tabIndex = on ? 0 : -1;
     t.panel.hidden = !on;
     const target = t.roles.length > 1 ? targetOf(t) : t.roles[0];
     if (on) {
      const many = t.roles.length > 1;
      info.hidden = !many;
      strip.textContent = '';
      t.roles.forEach((r, n) => {
       const li = el('li');
       const s = draft[r.key] ? shadeOf[draft[r.key]] : null;
       const short = !!s && !usable(r, draft[r.key]);
       const b = el('button', 'hwk__picker-slot' + (many && r === target ? ' is-target' : '') + (s ? '' : ' is-empty') + (short ? ' is-short' : ''));
       b.type = 'button'; b.dataset.slot = String(n);
       const text = r.label + ' · ' + r.qtyLabel + ': ' + (s ? s.name : S.slotEmpty) + (short ? ' (' + S.low + ')' : '') + (s ? '. ' + S.clearHint : '');
       b.setAttribute('aria-label', (many ? (n + 1) + '. ' : '') + text);
       b.append(swatch(s));
       if (many) b.appendChild(el('span', 'hwk__picker-num', String(n + 1)));
       if (short) b.appendChild(el('span', 'hwk__picker-warn', '!'));
       if (many && r === target) b.setAttribute('aria-current', 'true');
       // A tap on a filled place empties it (the only way a choice is dropped); in a tab with
       // places it also becomes the next place. An empty place of a one-role tab: its tooltip.
       b.addEventListener('click', () => {
        if (!s && !many) { showTip(b, text); return; }
        draft[r.key] = ''; if (many) t.armed = r; status.textContent = '';
        render('[data-slot="' + n + '"]'); paintPreview();
       });
       b.addEventListener('focus', () => showTip(b, text));
       b.addEventListener('mouseenter', () => showTip(b, text));
       b.addEventListener('blur', () => { if (tipFor === b) hideTip(); });
       b.addEventListener('mouseleave', () => { if (tipFor === b && document.activeElement !== b) hideSoon(); });
       li.appendChild(b); strip.appendChild(li);
      });
     }
     t.grid.replaceChildren(...t.top.map((v) => tile(t, v, false, target)));
     if (t.lowGrid) t.lowGrid.replaceChildren(...t.low.map((v) => tile(t, v, true, target)));
    });
    fitNames();
    const f = focusSel && (tabs[current].panel.querySelector(focusSel) || strip.querySelector(focusSel));
    if (f) (f.disabled ? tabs[current].tab : f).focus({ preventScroll: true });
   };
   // A tile name breaks between words only (kit-page.css): a word wider than the tile steps its
   // font down to 11px rather than split or cut (owner 13.12).
   const fitNames = () => {
    if (!d.open) return;
    const fit = (n) => {
     n.style.fontSize = '';
     let px = parseFloat(getComputedStyle(n).fontSize);
     while (n.scrollWidth > n.clientWidth + 0.5 && px > 11) { px = Math.max(11, px - 0.5); n.style.fontSize = px + 'px'; }
     return n.scrollWidth <= n.clientWidth + 0.5;
    };
    // Still too wide at 11px («Хеллкамельмейлер» at 320px): that tile takes two columns.
    tabs[current].panel.querySelectorAll('.hwk__picker-name').forEach((n) => {
     const tile = n.closest('.hwk__picker-tile');
     tile.classList.remove('is-wide');
     if (!fit(n)) { tile.classList.add('is-wide'); fit(n); }
    });
   };
   const pickTile = (t, v) => {
    status.textContent = ''; notify.hidden = true;
    const holder = t.roles.find((r) => draft[r.key] === v);
    if (t.roles.length === 1) {
     if (!holder && fits(t, t.roles[0], v)) draft[t.roles[0].key] = v;
    } else if (holder) {
     draft[holder.key] = ''; t.armed = holder;
    } else {
     const target = targetOf(t);
     if (!target) status.textContent = S.full;
     else if (fits(t, target, v)) { draft[target.key] = v; t.armed = null; }
    }
    render('[data-id="' + CSS.escape(v) + '"]'); paintPreview();
   };
   // A shade with no stock gets the kit's back-in-stock form (the template under the form);
   // a shade with some stock but too little only gets a line: the native subscription is for
   // zero stock only (KitPageLoader notifyTarget), so it is not offered there.
   const tpl = root.querySelector('template[data-hw-kit-picker-notify]');
   const showNotify = (v) => {
    const s = shadeOf[v];
    status.textContent = '';
    notify.textContent = '';
    notify.appendChild(el('p', 'hwk__picker-notify-title', S.notifyTitle + ': ' + s.name));
    if (s.notify && tpl) {
     const f = tpl.content.firstElementChild.cloneNode(true);
     const set = (n, val) => { const inp = f.querySelector('input[name="' + n + '"]'); if (inp) inp.value = val; };
     set('productId', v); set('productNumber', s.notify.number || ''); set('productName', s.notify.name || '');
     const btn = f.querySelector('[data-hollywool-subscribe-product]');
     if (btn) btn.dataset.productNumber = s.notify.number || '';
     const box = f.querySelector('input[name="notificationConsent"]');
     const lab = f.querySelector('.form-check-label');
     if (box && lab) { box.id = 'hollywool-kit-picker-notification-' + v; lab.htmlFor = box.id; }
     f.addEventListener('submit', (e) => { e.preventDefault(); sendSubscription(f); });
     notify.appendChild(f);
    } else {
     notify.firstChild.textContent = s.name;
     notify.appendChild(el('p', 'hwk__picker-hint', S.fewLeft));
    }
    notify.hidden = false;
    notify.scrollIntoView({ block: 'nearest' });
    const first = notify.querySelector('input[type="email"]');
    if (first) first.focus({ preventScroll: true });
   };
   const show = (i) => { current = i; notify.hidden = true; status.textContent = ''; render(); };

   const close = (apply) => {
    if (d.open) d.close();
    d.remove();
    document.body.classList.remove('is-hw-sheet-open');
    const changed = roles.some((r) => draft[r.key] !== start[r.key]);
    const liveOpener = form.querySelector('[data-hw-kit-picker-open]') || opener;
    if (liveOpener) { liveOpener.setAttribute('aria-expanded', 'false'); liveOpener.focus({ preventScroll: true }); }
    if (apply && changed) {
     const map = {};
     roles.forEach((r) => { map[r.key] = draft[r.key]; });
     applyRolesToForm(map, null);
     runRecalc('recalc', (eff) => fallbackSubmit(eff));
    }
   };
   closeBtn.addEventListener('click', () => close(false));
   cancelBtn.addEventListener('click', () => close(false));
   doneBtn.addEventListener('click', () => close(true));
   // Escape closes an open tooltip first, then the dialog.
   d.addEventListener('cancel', (e) => { e.preventDefault(); if (tipFor) hideTip(); else close(false); });
   d.addEventListener('click', (e) => { if (e.target === d) close(false); });
   // The first tab with an empty place opens first; else the main colour.
   const firstOpen = tabs.findIndex((t) => t.roles.some((r) => !draft[r.key]));
   current = firstOpen < 0 ? 0 : firstOpen;
   render();
   root.appendChild(d);
   document.body.classList.add('is-hw-sheet-open');
   if (opener) opener.setAttribute('aria-expanded', 'true');
   if (typeof d.showModal === 'function') d.showModal(); else d.setAttribute('open', '');
   fitNames();
   paintPreview();
  };
  root.addEventListener('click', (e) => {
   const b = e.target && e.target.closest ? e.target.closest('[data-hw-kit-picker-open]') : null;
   if (!b || !form.contains(b) || form.classList.contains('is-busy')) return;
   openPicker(b);
  });
  // From here the row replaces the role lists (kit-page.css); set on every kit page, as a size
  // change by recalc can bring the picker to a page that had none. A late script shifts the
  // page once; no height is held (an empty block looked broken, owner 13.12).
  root.classList.add('is-picker-ready');
  // A choice made before the script ran still needs a server total.
  const pdfChanged = () => {
   const pdf = pdfBox();
   return pdf && pdf.checked !== pdf.defaultChecked;
  };
  syncPdf();
  if (pdfChanged() || [...form.querySelectorAll('input[type="radio"][name^="role["]')].some((r) => r.checked !== r.defaultChecked)) {
   runRecalc('recalc', (eff) => fallbackSubmit(eff));
  }
  const resetAddNavigation = (retry = false) => {
   window.clearTimeout(addNavigationTimer);
   addNavigationTimer = null;
   form.inert = false;
   form.removeAttribute('aria-busy');
   if (addStatus) addStatus.textContent = retry ? addStatus.dataset.retry : '';
   if (restoreAddFocus && document.activeElement === document.body) addButton()?.focus({ preventScroll: true });
   restoreAddFocus = false;
  };
  window.addEventListener('pageshow', (e) => {
   const returnedFromAdd = e.persisted && addSubmitted;
   if (returnedFromAdd) {
    addSubmitted = false;
    resetAddNavigation();
   }
   syncPdf();
   if (!e.persisted && (recalcPending || !pdfChanged())) return;
   if (!returnedFromAdd && !recalcPending && !needsFreshTotal && !pdfChanged()) return;

   // A saved page can hold the pre-recalculation total and the intent from a fallback POST.
   fallbackNavigating = false;
   form.querySelectorAll('[data-hw-kit-temp-intent]').forEach((input) => input.remove());
   runRecalc('recalc', () => {
    needsFreshTotal = true;
    setBusy(false);
    form.querySelectorAll('[data-hw-kit-nojs]').forEach((row) => { row.hidden = false; });
   });
  });

  // Never submit while a recalculation is in flight and never auto-submit a new price the shopper
  // has not seen and confirmed with an explicit click.
  form.addEventListener('submit', (e) => {
   if (addNavigationTimer !== null) {
    e.preventDefault();
    return;
   }
   if (e.submitter && e.submitter.value === 'preview-pattern-points') {
    e.preventDefault();
    runRecalc('preview-pattern-points', (eff) => fallbackSubmit(eff));
    return;
   }
   const pdf = pdfBox();
   if (e.submitter === addButton() && pdf && !pdf.checked && form.querySelector('#hwk-pdf-step')) {
    e.preventDefault();
    pdfPrompted = true;
    syncPdf();
    pdf.focus({ preventScroll: true });
    form.querySelector('#hwk-pdf-step').scrollIntoView({
     block: 'center',
     behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
    });
   } else if (activeCtrl || fallbackNavigating) {
    e.preventDefault();
   } else if (e.submitter === addButton()) {
    addSubmitted = true;
    // A stopped navigation leaves this page open. Retrying the POST uses the same ik.
    addNavigationTimer = window.setTimeout(() => resetAddNavigation(true), 10000);
    restoreAddFocus = form.contains(document.activeElement);
    // Inert blocks interaction while keeping the controls in the native POST.
    form.inert = true;
    form.setAttribute('aria-busy', 'true');
    if (addStatus) addStatus.textContent = addStatus.dataset.pending;
   }
  });
 }

 // Gallery: thumbnails and arrows switch the large photo without leaving the page.
 const gallery = root.querySelector('[data-hw-kit-gallery]');
 if (gallery) {
  const pics = [...gallery.querySelectorAll('[data-hw-kit-pic]')];
  const stage = gallery.querySelector('[data-hw-kit-stage]');
  const img = stage && stage.querySelector('img');
  const caption = gallery.querySelector('[data-hw-kit-caption]');
  const steps = [...gallery.querySelectorAll('[data-hw-kit-step]')];
  let at = 0;
  let picSeq = 0;
  // A photo that does not answer within this time counts as dead (data-probe-ms only for tests).
  const PROBE_MS = Number(gallery.dataset.probeMs) || 8000;
  // Codex #2336 (round 24, simplified): a frame is one photo with its own address chain (srcset photo
  // -> plain photo -> original). The stage always knows which frame it is loading (`onStage`), and
  // its one load listener updates the picture's text, link and markers from that frame, so the
  // caption can never name another photo. One error listener walks the frame's chain; a chain that
  // runs dry gives the stage back once to the last frame that really showed (or the first frame),
  // and a frame that fails on its way back is good no longer (one pass, no loop). A click takes
  // the stage over only once one of its addresses has loaded offscreen.
  const markSteps = () => steps.forEach((b) => { b.disabled = (Number(b.dataset.hwKitStep) < 0 && at === 0) || (Number(b.dataset.hwKitStep) > 0 && at === pics.length - 1); });
  const chainOf = (p) => {
   const src = p.dataset.stageSrc || p.dataset.src;
   const srcset = p.dataset.stageSrcset || '';
   const c = [];
   if (srcset) c.push([src, srcset]);
   c.push([src, '']);
   if (p.dataset.src !== src) c.push([p.dataset.src, '']);
   return c;
  };
  const first = { idx: 0, chain: [], at: 0 };
  let onStage = first; // the frame the stage is loading or showing
  let good = null; // the last frame that really showed, with the exact file that loaded
  // The clicked frame now loading on stage, not shown yet: `retry` probes its remaining addresses
  // offscreen if the stage fails it.
  let pending = null;
  let putSeq = 0; // every address put on stage gets its own number (a watchdog owns one put)
  const put = (frame, src, srcset) => {
   putSeq += 1;
   onStage = frame;
   if (srcset) img.srcset = srcset; else img.removeAttribute('srcset');
   if (img.getAttribute('src') === src) img.removeAttribute('src'); // Chromium keeps a broken img for the same src
   img.src = src;
  };
  // Runs from the stage's load listener only: the text always names the visible photo.
  const apply = (frame) => {
   const p = pics[frame.idx];
   if (p) {
    at = frame.idx;
    markSteps();
    stage.href = p.dataset.src;
    pics.forEach((x, j) => (j === at ? x.setAttribute('aria-current', 'true') : x.removeAttribute('aria-current')));
    if (caption) caption.textContent = caption.dataset.template.replace('%label%', p.dataset.label || '').replace('%n%', String(at + 1)).replace('%count%', String(pics.length));
    img.alt = p.dataset.alt || '';
    img.removeAttribute('width'); img.removeAttribute('height');
   }
   // Round 16: the good frame keeps the exact file that loaded (cached), not its srcset — after a
   // resize the srcset would pick a bigger file that may hang or be gone.
   good = { frame, src: img.currentSrc || img.src };
  };
  const broken = () => img.complete && img.naturalWidth === 0;
  // Round 18: an address put straight on stage that neither loads nor fails within PROBE_MS counts
  // as dead. Round 20: the watchdog stands down once the stage has loaded, so a later load the
  // browser starts by itself (a new srcset pick after a rotation) is never mistaken for a hang.
  let heal = null;
  let arms = 0;
  let armed = 0; // the one watchdog that still counts; 0 once the stage has loaded
  const watch = () => {
   const mine = putSeq;
   const arm = ++arms;
   armed = arm;
   setTimeout(() => { if (armed === arm && putSeq === mine && !(img.complete && img.naturalWidth > 0)) heal(true); }, PROBE_MS);
  };
  const restore = () => {
   if (good && img.src !== good.src) {
    img.classList.remove('is-swapping'); // a known, cached picture: no dimming while it comes back
    // Round 24: the frame comes back with a fresh walk of its own chain (its last walk may have run
    // dry), so if the cached file fails now its other addresses are still tried, once.
    put({ idx: good.frame.idx, chain: good.frame.chain, at: -1 }, good.src, '');
    watch();
   } else if (!good && onStage.chain !== first.chain && first.chain.length) {
    first.at = 0;
    put(first, first.chain[0][0], first.chain[0][1]);
    watch();
   } else {
    img.classList.remove('is-swapping');
   }
  };
  heal = (hung) => {
   if (!hung && !broken()) return;
   // Round 22: the good frame that fails on stage itself is good no longer.
   if (good && img.src === good.src) good = null;
   // Round 15: a frame that never showed gives the stage back at once and keeps looking offscreen;
   // an arrow then moves on past it.
   if (pending) { const { retry } = pending; pending = null; restore(); retry(); return; }
   const f = onStage;
   while (++f.at < f.chain.length) {
    const [src, srcset] = f.chain[f.at];
    if (src && (src !== img.getAttribute('src') || srcset !== (img.getAttribute('srcset') || ''))) { put(f, src, srcset); watch(); return; }
   }
   restore();
  };
  if (img) {
   const initSrc = img.getAttribute('src');
   const initSrcset = img.getAttribute('srcset') || '';
   const initHref = stage.getAttribute('href');
   if (initSrc) first.chain.push([initSrc, initSrcset]);
   if (initSrcset && initSrc) first.chain.push([initSrc, '']);
   if (initHref && initHref !== initSrc) first.chain.push([initHref, '']);
   img.addEventListener('error', () => heal());
   img.addEventListener('load', () => {
    if (img.naturalWidth === 0) return;
    armed = 0;
    pending = null;
    // The dim fades out two frames later (so the swap transition runs), unless a newer frame is
    // already loading on stage — its own load, or restore(), lifts the dim then.
    requestAnimationFrame(() => requestAnimationFrame(() => { if (!pending) img.classList.remove('is-swapping'); }));
    apply(onStage);
   });
   let resizeT = 0;
   window.addEventListener('resize', () => {
    clearTimeout(resizeT);
    resizeT = setTimeout(() => {
     // Round 20: a new srcset pick after a rotation gets its own full PROBE_MS, then counts as hung.
     if (!(img.complete && img.naturalWidth > 0)) watch();
     if (typeof img.decode !== 'function') return;
     const was = img.getAttribute('src') + ' ' + (img.getAttribute('srcset') || '');
     img.decode().catch(() => {
      if (was === img.getAttribute('src') + ' ' + (img.getAttribute('srcset') || '')) heal();
     });
    }, 300);
   });
   if (img.complete) {
    if (img.naturalWidth > 0) good = { frame: first, src: img.currentSrc || img.src };
    else heal();
   } else {
    watch(); // the server-rendered first frame may hang too
   }
  }
  const show = (i, dir) => {
   if (!pics.length || !img) return;
   // Round 3: the index, arrows and markers follow the frame that really lands.
   const idx = Math.max(0, Math.min(pics.length - 1, i));
   const p = pics[idx];
   const candidates = chainOf(p); // #2264 uncropped stage photo; owner 15.12 sharp srcset
   const myPicSeq = ++picSeq;
   if (onStage.idx === idx && img.getAttribute('src') === candidates[0][0] && (img.getAttribute('srcset') || '') === candidates[0][1] && img.complete && img.naturalWidth > 0) {
    pending = null;
    onStage = { idx, chain: candidates, at: 0 };
    apply(onStage); // already on stage: only the text needs to catch up
    return;
   }
   const probe = (src, srcset) => new Promise((resolve) => {
    // Round 16: a hanging address counts as dead after a while, so an arrow moves on past it.
    // Round 17: it answers with the exact file that loaded (srcset already resolved for this
    // screen), so the stage gets that cached file and cannot pick another one that may hang.
    setTimeout(() => resolve(null), PROBE_MS);
    const cand = new Image();
    if (srcset) { cand.sizes = img.sizes; cand.srcset = srcset; }
    cand.src = src;
    const loaded = () => resolve(cand.currentSrc || cand.src);
    if (typeof cand.decode === 'function') {
     cand.decode().then(loaded, () => resolve(null));
    } else {
     cand.onload = loaded;
     cand.onerror = () => resolve(null);
     if (cand.complete) { if (cand.naturalWidth > 0) loaded(); else resolve(null); }
    }
   });
   // The addresses are probed offscreen one by one; the stage is untouched until one loads.
   // Every address dead: an arrow keeps looking the same way, a thumbnail click changes nothing.
   const step = (k) => {
    if (myPicSeq !== picSeq) return;
    if (k >= candidates.length) {
     if (dir && idx + dir >= 0 && idx + dir < pics.length) show(idx + dir, dir);
     return;
    }
    probe(candidates[k][0], candidates[k][1]).then((file) => {
     if (myPicSeq !== picSeq) return;
     if (!file) { step(k + 1); return; }
     const mine = { retry: () => step(k + 1) };
     pending = mine;
     img.classList.add('is-swapping');
     put({ idx, chain: candidates, at: k }, file, '');
     // Round 17: the stage load that never answers fails like an error: the stage goes back and
     // the frame keeps looking offscreen.
     setTimeout(() => { if (pending === mine) { pending = null; restore(); mine.retry(); } }, PROBE_MS);
    });
   };
   step(0);
  };
  pics.forEach((p, i) => p.addEventListener('click', (e) => { e.preventDefault(); show(i); }));
  steps.forEach((b) => b.addEventListener('click', () => show(at + Number(b.dataset.hwKitStep), Number(b.dataset.hwKitStep))));
 }

 // Tabs: original photos, colours on the photo (with a try-on), colours on the schematic. The
 // template renders only the tabs this kit has; the try-on paints on demand (hooks below).
 const onView = {};
 const views = media && media.querySelector('[data-hw-kit-views]');
 const tabs = views ? [...views.querySelectorAll('[data-hw-kit-view]')] : [];
 tabs.forEach((b) => {
  const panel = document.getElementById(b.getAttribute('aria-controls'));
  if (panel) panel.inert = panel.hidden;
 });
 const select = (key) => {
  tabs.forEach((b) => {
   const on = b.dataset.hwKitView === key && !b.hidden;
   b.setAttribute('aria-pressed', String(on));
   const panel = document.getElementById(b.getAttribute('aria-controls'));
   if (panel) {
    panel.hidden = !on;
    panel.inert = !on;
   }
  });
  if (onView[key]) onView[key]();
 };
 const syncMediaTabs = () => {
  const hasTryOn = !!(tryOn && tryOn.zones);
  const fitTab = tabs.find((b) => b.dataset.hwKitView === 'fit');
  const colorsTab = tabs.find((b) => b.dataset.hwKitView === 'colors');
  const hasSchematic = !!root.querySelector('#hwk-view-colors [data-hw-kit-scheme]');
  if (fitTab) fitTab.hidden = !hasTryOn;
  if (colorsTab) colorsTab.hidden = !hasSchematic; // the item's own sketch or schematic only
  const sketchWrap = media && media.querySelector('[data-hw-kit-sketch-wrap]');
  if (sketchWrap) sketchWrap.hidden = !hasTryOn;
  if (views) {
   const visibleCount = tabs.filter((b) => !b.hidden).length;
   views.hidden = visibleCount < 2;
  }
  const active = tabs.find((b) => b.getAttribute('aria-pressed') === 'true');
  if (active && active.hidden) select('photos');
  const open = root.querySelector('[data-hw-kit-fit-open]');
  if (open) open.hidden = !(fitTab && !fitTab.hidden);
 };
 if (views && tabs.length >= 2) {
  tabs.forEach((b) => b.addEventListener('click', () => { if (!b.hidden) select(b.dataset.hwKitView); }));
  syncMediaTabs();
  root.addEventListener('click', (e) => {
   const open = e.target && e.target.closest ? e.target.closest('[data-hw-kit-fit-open]') : null;
   if (!open || !root.contains(open)) return;
   const tab = tabs.find((b) => b.dataset.hwKitView === 'fit' && !b.hidden);
   if (!tab) return;
   select('fit');
   const reducedMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
   media.scrollIntoView({ block: 'start', behavior: reducedMotion ? 'auto' : 'smooth' });
   tab.focus({ preventScroll: true });
  });
 }
 onShadesUpdated = () => {
  syncMediaTabs();
 };

 // 12.12: the try-on photo 404'd (kit-fit published after the page named it) and the frame and
 // "Original" stayed empty. Show the gallery's stage photo instead, once (no loop if it fails too).
 // Capture phase: error does not bubble, and the phone sample is re-rendered with the form.
 const fitFallback = (img) => {
  const stage = media && media.querySelector('.hwk__photo');
  if (!stage || img.dataset.hwKitFallback) return;
  img.dataset.hwKitFallback = 'wait';
  // Only a gallery photo that actually loaded; frames still in the page wait for its next load
  // (no listener per frame). A broken one is not requested a second time.
  const use = () => {
   if (!stage.naturalWidth) return;
   root.querySelectorAll('[data-hw-kit-fit] > img[data-hw-kit-fallback="wait"], [data-hw-kit-draft] > img[data-hw-kit-fallback="wait"]').forEach((i) => {
    i.dataset.hwKitFallback = '1'; i.src = stage.currentSrc || stage.src;
   });
  };
  if (stage.complete) use();
  // One permanent listener per gallery photo: the gallery reuses the same <img> for every
  // thumbnail, so each later load also serves frames that failed meanwhile.
  if (!stage.dataset.hwKitFallbackWait) {
   stage.dataset.hwKitFallbackWait = '1';
   stage.addEventListener('load', use);
  }
 };
 const isFitPhoto = (t) => t && t.tagName === 'IMG' && t.parentElement && t.parentElement.matches('[data-hw-kit-fit], [data-hw-kit-draft]');
 root.addEventListener('error', (e) => { if (isFitPhoto(e.target)) fitFallback(e.target); }, true);
 root.querySelectorAll('[data-hw-kit-fit] > img').forEach((img) => { if (img.complete && !img.naturalWidth) fitFallback(img); });

 if (!media || !tryOn || !tryOn.zones) return;

 // Colour try-on: the textile close-up recoloured per yarn zone with the chosen shades (see HWTryOn).
 // Two frames may show it: the "Colours on the photo" tab and the phone sample in the colour step.
 const currentFrames = () => [...root.querySelectorAll('[data-hw-kit-fit]')];
 let prepared = null;
 let original = false;
 let pixels = null;
 const finish = (box, mode) => {
  box.dataset.mode = mode; box.setAttribute('aria-busy', 'false');
  const err = box.querySelector('[data-hw-kit-fit-error]');
  if (err) err.hidden = mode !== 'error';
 };
 const picture = (src) => new Promise((resolve, reject) => {
  const image = new Image();
  image.onload = () => resolve(image); image.onerror = reject; image.src = src;
 });
 const bytes = (image, w, h) => {
  if (image.naturalWidth !== w || image.naturalHeight !== h) throw Error('Try-on file has the wrong size');
  const c = document.createElement('canvas'); c.width = w; c.height = h;
  const ctx = c.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(image, 0, 0);
  return ctx.getImageData(0, 0, w, h).data;
 };
 // A mask next to zones.json, with the same version query. 12.12 (Aki): the mask URL had no
 // query and a one-day cache, so a returning browser paired the new 800x1200 zones with its
 // cached 1600 px mask, bytes() threw "wrong size" and the buyer saw the error.
 const maskUrl = (zonesUrl, mask) => {
  const q = zonesUrl.indexOf('?'), path = q < 0 ? zonesUrl : zonesUrl.slice(0, q);
  return path.slice(0, path.lastIndexOf('/') + 1) + mask.split('/').pop() + (q < 0 ? '' : zonesUrl.slice(q));
 }; // maskUrl-end
 // Photo, zone masks (ceil(zones/4) RGBA layers, zone j = layer floor(j/4), channel j%4) and
 // the zones' means.
 const ready = () => prepared || (prepared = fetch(tryOn.zones, { credentials: 'same-origin' }).then((r) => {
  if (!r.ok) throw Error('zones.json ' + r.status);
  return r.json();
 }).then((data) => {
  const { w, h } = tryOn.frame;
  const zones = data.zones || [];
  if (data.w !== w || data.h !== h || !zones.length) throw Error('Try-on zones do not match the photo');
  if (zones.length > T.TRYON.zones) throw Error('Try-on has more than ' + T.TRYON.zones + ' colour zones');
  return Promise.all([picture(tryOn.textile), ...zones.map((z) => picture(maskUrl(tryOn.zones, z.mask)))]).then(([photo, ...ims]) => {
   const masks = new Uint8ClampedArray(w * h * 4 * Math.ceil(ims.length / 4));
   ims.forEach((im, j) => { const d = bytes(im, w, h); const off = Math.floor(j / 4) * w * h * 4; for (let i = 0; i < d.length; i += 4) masks[off + i + (j % 4)] = d[i]; });
   const px = bytes(photo, w, h);
   // Each zone's pixel sample for the zone fit (with every zone's mask there), once per photo.
   const shape = T.validShape(data.skeinShape) ? data.skeinShape : undefined;
   return { w, h, photo: px, masks, zones: zones.map((z, j) => ({ ...zoneOf(z), shape, sample: T.zoneSample(px, masks, j, w * h, zones.length), fits: new Map() })) };
  });
 }).catch((e) => { prepared = null; throw e; }));
 // One zones.json zone as the recolour reads it; mix keeps only well-formed held strands.
 const zoneOf = (z) => ({
  role: z.role, mean: z.mean, ok: T.validMean(z.mean), hi: T.validHi(z.lHi) ? z.lHi : undefined,
  mix: Array.isArray(z.mix) ? z.mix.filter((m) => m && typeof m.role === 'string' && Number.isFinite(m.share) && m.share > 0 && m.share < 1) : [],
 }); // zoneOf-end
 // A strand held together with the zone's yarn (zones.json mix: role, share = the sketch's layer
 // opacity) tints the zone: its OKLab is mixed into the zone target before the recolour, so the
 // photo and the sketch show the same two-strand colour. No mix or no chosen shade: unchanged.
 const heldMix = (target, mix, labOfRole) => mix.reduce((t, m) => {
  const lab = labOfRole(m.role);
  return t && lab ? t.map((v, i) => v + m.share * (lab[i] - v)) : t;
 }, target); // heldMix-end
 // Zone fits (round 8f): one synchronous fit per tap (T.fitZones), cached in each zone - a
 // lone zone under its own shade, a zone with a neighbour under every zone's shade - so the
 // frame is drawn with exactly the parameters the fit was solved with.
 const targetsOf = (p, list) => p.zones.map((z) => {
  const shade = list.find((s) => s.role === z.role);
  return heldMix(shade ? labOf(shade) : null, z.mix, (role) => { const s = list.find((x) => x.role === role); return s ? labOf(s) : null; });
 });
 const zonesOf = (p, list) => {
  const targets = targetsOf(p, list);
  const fits = T.fitZones(p.zones.map((z, j) => ({ mean: z.mean, target: targets[j], hi: z.hi, shape: z.shape, sample: z.sample, fits: z.fits })));
  return p.zones.map((z, j) => ({ mean: z.mean, target: targets[j] || z.mean, hi: z.hi, fit: fits[j] || undefined }));
 };
 // Recoloured pixels as a canvas: WebGL2 when it works, else the same maths on the CPU.
 const recolour = (p, list = shades) => {
  const zones = zonesOf(p, list);
  let c = T.renderGL(p.photo, p.masks, p.w, p.h, zones);
  if (c) media.dataset.tryOnPath = 'webgl2';
  else {
   c = document.createElement('canvas'); c.width = p.w; c.height = p.h;
   const ctx = c.getContext('2d');
   const img = ctx.createImageData(p.w, p.h);
   img.data.set(T.render2d(p.photo, p.masks, zones));
   ctx.putImageData(img, 0, 0);
   media.dataset.tryOnPath = 'canvas2d';
  }
  return c;
 };
 const paint = () => {
  const boxes = currentFrames().filter((b) => b.getClientRects().length && !b.closest('[hidden]'));
  if (shades.length < 1 || original) { boxes.forEach((b) => finish(b, 'original')); return; }
  const shadeKey = JSON.stringify(shades);
  const waiting = boxes.filter((b) => b.dataset.mode !== 'selected' || b.dataset.hwKitPaintedKey !== shadeKey);
  if (!waiting.length) return;
  waiting.forEach((b) => {
   if (b.dataset.mode !== 'selected') b.dataset.mode = 'pending';
   b.setAttribute('aria-busy', 'true');
  });
  ready().then((p) => {
   requestAnimationFrame(() => {
    // "Original" pressed while the masks loaded: the buyer asked for the photo, keep it.
    if (original) { waiting.forEach((b) => finish(b, 'original')); return; }
    try {
     pixels = pixels || recolour(p);
     waiting.forEach((b) => {
      const canvas = b.querySelector('canvas');
      const ctx = canvas.getContext('2d');
      ctx.drawImage(pixels, 0, 0, canvas.width, canvas.height);
      b.dataset.hwKitPaintedKey = shadeKey;
      finish(b, 'selected');
     });
    } catch (e) { waiting.forEach((b) => finish(b, original ? 'original' : 'error')); }
   });
  }).catch(() => waiting.forEach((b) => finish(b, original ? 'original' : 'error')));
 };
 const syncCompares = () => {
  root.querySelectorAll('[data-hw-kit-compare]').forEach((x) => {
   x.setAttribute('aria-pressed', String(original));
   x.textContent = original ? x.dataset.on : x.dataset.off;
  });
 };
 root.addEventListener('click', (e) => {
  const z = e.target && e.target.closest ? e.target.closest('[data-hw-kit-fit-zoom]') : null;
  if (z && root.contains(z)) {
   e.preventDefault();
   const frame = media.querySelector('#hwk-view-fit [data-hw-kit-fit]');
   const img = frame && frame.querySelector('img');
   const cap = media.querySelector('#hwk-view-fit [data-hw-kit-shade-caption]');
   const painted = !original && shades.length >= 1 && pixels;
   const src = painted ? pixels.toDataURL('image/png') : (img ? img.currentSrc || img.src : '');
   // The original photo keeps its own alt; only the recolour is described by the chosen shades.
   if (src) sheet(src, painted ? (cap ? cap.textContent : '') : (img ? img.alt : ''));
   return;
  }
  const c = e.target && e.target.closest ? e.target.closest('[data-hw-kit-compare]') : null;
  if (!c || !root.contains(c)) return;
  original = !original;
  syncCompares();
  currentFrames().forEach((b) => { if ((b.dataset.mode === 'selected' || b.dataset.mode === 'pending') && original) finish(b, 'original'); });
  if (!original) currentFrames().forEach((b) => { b.dataset.mode = 'original'; });
  paint();
 });
 const revealSample = () => {
  const sample = root.querySelector('[data-hw-kit-sample]');
  if (sample) {
   sample.hidden = shades.length < 1;
   if (!sample.hidden && sample.getClientRects().length) paint();
  }
  syncMediaTabs();
  syncCompares();
 };
 revealSample();

 // Sketch: the front view with the chosen shades (no stitches, no chart).
 const sketch = media.querySelector('[data-hw-kit-sketch]');
 const drawSketch = (force) => {
  if (!sketch || (sketch.firstChild && !force)) return;
  const body = 'M 192 103 Q 210 92 215 79 Q 250 102 285 79 Q 291 93 308 103 C 345 106 368 124 386 159 Q 415 214 441 290 L 488 430 Q 469 445 439 450 Q 410 392 385 339 Q 357 287 345 251 Q 348 306 348 363 L 352 472 Q 345 487 333 492 Q 250 497 167 492 Q 155 487 148 472 L 152 363 Q 152 306 155 251 Q 143 287 115 339 Q 90 392 61 450 Q 31 445 12 430 L 59 290 Q 85 214 114 159 C 132 124 155 106 192 103 Z';
  const top = 'M 210 90 Q 231 101 250 101 Q 269 101 290 90 Q 301 107 309 109 Q 294 135 250 136 Q 206 135 191 109 Q 199 105 210 90Z';
  const lower = 'M 150 459 Q 250 470 350 459 L 352 472 Q 345 487 333 492 Q 250 497 167 492 Q 155 487 148 472Z';
  const leftCuff = 'M 21 404 Q 45 418 73 424 L 61 450 Q 31 445 12 430Z';
  const rightCuff = 'M 479 404 Q 455 418 427 424 L 439 450 Q 469 445 488 430Z';
  const pt = (x, y) => x.toFixed(1) + ' ' + y.toFixed(1);
  const line = (x1, y1, x2, y2) => '<path d="M ' + pt(x1, y1) + ' L ' + pt(x2, y2) + '"/>';
  const base = hexOf(0, '#d3bd9f'), motif = hexOf(1, '#654038'), ink = '#302822', id = 'hwks';
  const hemRibs = Array.from({ length: 39 }, (_, j) => { const x = 155 + j * 5, k = (x - 250) / 100; return line(x, 466 - k * k * 6, x, 492 - k * k * 6); }).join('');
  const cuffRibs = Array.from({ length: 10 }, (_, j) => { const x = 20 + j * 5, y = 409 + (x - 20) * 0.31; return line(x, y, x - 9, y + 23) + line(500 - x, y, 509 - x, y + 23); }).join('');
  const collarRibs = Array.from({ length: 19 }, (_, j) => { const t = (j - 9) * 5.5, k = t / 50; return line(250 + t, 104 - 16 * k * k, 250 + t * 1.16, 132 - 23 * k * k); }).join('');
  sketch.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 555" aria-hidden="true" focusable="false">' +
   '<defs><clipPath id="' + id + '"><path d="' + body + '"/></clipPath><clipPath id="' + id + 'h"><path d="' + lower + '"/></clipPath><clipPath id="' + id + 'c"><path d="' + leftCuff + '"/><path d="' + rightCuff + '"/></clipPath><clipPath id="' + id + 'n"><path d="' + top + '"/></clipPath><clipPath id="' + id + 'v"><path d="M 120 150 Q 152 113 191 109 Q 209 136 250 136 Q 291 136 309 109 Q 348 113 380 150 L 438 231 Q 351 266 250 291 Q 149 266 62 231 Z"/></clipPath><mask id="' + id + 'y" x="0" y="0" width="500" height="555" maskUnits="userSpaceOnUse" style="mask-type:alpha"><image href="' + tryOn.yoke + '" x="0" y="0" width="500" height="555" preserveAspectRatio="none"/></mask></defs>' +
   '<rect width="500" height="555" rx="13" fill="#f6f2ec"/><ellipse cx="250" cy="506" rx="119" ry="9" fill="' + ink + '" opacity=".08"/>' +
   '<g transform="translate(18 6) scale(.928)"><path d="' + body + '" fill="' + base + '" stroke="' + ink + '" stroke-width="2" stroke-opacity=".57" stroke-linejoin="round"/>' +
   '<g clip-path="url(#' + id + ')"><g clip-path="url(#' + id + 'v)"><rect width="500" height="555" fill="' + motif + '" mask="url(#' + id + 'y)"/></g>' +
   '<g stroke="' + ink + '" stroke-opacity=".21" fill="none" stroke-width="1.1"><path d="' + top + '" fill="' + base + '" stroke-width="1.6"/>' +
   '<path d="' + lower + '" stroke-width="1.3"/><path d="' + leftCuff + '" stroke-width="1.3"/><path d="' + rightCuff + '" stroke-width="1.3"/>' +
   '<g clip-path="url(#' + id + 'h)">' + hemRibs + '</g><g clip-path="url(#' + id + 'c)">' + cuffRibs + '</g><g clip-path="url(#' + id + 'n)">' + collarRibs + '</g>' +
   '<path d="M 155 251 Q 161 275 158 296 M 345 251 Q 339 275 342 296 M 165 441 Q 250 448 335 441" stroke-opacity=".12"/></g></g></g></svg>';
 };
 onView.fit = paint;
 onView.colors = drawSketch;
 // The colour picker's frame: its own canvas from the draft list; the page's shades, pixels and
 // «original» switch stay as they are. A newer draft wins over a slower earlier one.
 previewShades = (box, list) => {
  const key = JSON.stringify(list);
  box.dataset.hwKitDraftKey = key;
  if (list.length < 1) { finish(box, 'original'); return; }
  if (box.dataset.mode !== 'selected') box.dataset.mode = 'pending';
  box.setAttribute('aria-busy', 'true');
  ready().then((p) => requestAnimationFrame(() => {
   if (!box.isConnected || box.dataset.hwKitDraftKey !== key) return;
   try {
    const canvas = box.querySelector('canvas'), drawn = recolour(p, list);
    canvas.getContext('2d').drawImage(drawn, 0, 0, canvas.width, canvas.height);
    finish(box, 'selected');
   } catch (e) { finish(box, 'error'); }
  })).catch(() => { if (box.dataset.hwKitDraftKey === key) finish(box, 'error'); });
 };
 onShadesUpdated = () => {
  pixels = null;
  syncMediaTabs();
  if (sketch && sketch.firstChild) drawSketch(true);
  revealSample();
  paint();
 };

})();
