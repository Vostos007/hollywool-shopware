'use strict';
const assert = require('node:assert/strict');
const engine = require('../../src/Resources/public/hollywool-engage-jumps-engine.js');
const deals = JSON.parse(require('node:fs').readFileSync(0, 'utf8'));
const journals = [];
for (const deal of deals) {
    const journal = [[500, 0]];
    const simulation = engine.create(deal, journal);
    let x = 500;
    for (let t = 100; t <= deal.durationMs && !simulation.state.won && !simulation.state.hit; t += 100) {
        const landed = Object.keys(simulation.state.visited).map(Number);
        const next = Math.min(deal.platforms.length - 1, (landed.length ? Math.max(...landed) : 0) + 1);
        const target = deal.platforms[next].x;
        x += Math.max(-140, Math.min(140, target - x));
        journal.push([x, t]);
        simulation.advance(t);
    }
    assert.equal(simulation.state.won, 1, `unreachable seed ${deal.seed} level ${deal.levelId}`);
    assert.ok(simulation.state.cleared >= 5, `winning route cannot meet the standard minimum, seed ${deal.seed} level ${deal.levelId}`);
    assert.ok(journal.length <= 500);
    if (process.argv.includes('--journal')) { console.log(JSON.stringify(journal)); }
    if (process.argv.includes('--journals')) { journals.push(journal); }
}
if (process.argv.includes('--journals')) { console.log(JSON.stringify(journals)); }
else if (!process.argv.includes('--journal')) { console.log(`PASS: ${deals.length} generated routes`); }
