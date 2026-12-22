'use strict';
const assert = require('node:assert/strict');
const engine = require('../../src/Resources/public/hollywool-engage-jumps-engine.js');
const fs = require('node:fs');
const input = JSON.parse(fs.readFileSync(0, 'utf8'));
for (const item of input) {
    assert.deepEqual(engine.replay(item.deal, item.journal, item.elapsed), item.stats);
}
console.log('PASS: PHP/JS vertical replay');
