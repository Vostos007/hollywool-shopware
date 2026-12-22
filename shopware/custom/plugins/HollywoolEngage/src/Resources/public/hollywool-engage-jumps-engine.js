// The integer movement model mirrors VerticalJumps.php. Rendering is separate.
(function (root, factory) {
    'use strict';
    var engine = factory();
    if (typeof module !== 'undefined' && module.exports) { module.exports = engine; }
    if (root) { root.HwVerticalJumps = engine; }
}(typeof window !== 'undefined' ? window : null, function () {
    'use strict';

    function create(deal, journal) {
        var state = {
            x: 500, y: 0, velocity: deal.bounceVelocity, height: 0, cleared: 0, stars: 0,
            hit: 0, won: 0, runMs: 0, lastBounce: -1000, lastPlatform: 0, visited: {}, broken: {}, moveIndex: 1
        };
        function advance(elapsed) {
            var limit = Math.min(deal.durationMs, elapsed);
            while (!state.hit && !state.won && state.runMs + 20 <= limit) {
                var t = state.runMs + 20;
                while (journal[state.moveIndex] && journal[state.moveIndex][1] <= t) {
                    state.x = journal[state.moveIndex][0];
                    state.moveIndex++;
                }
                var previousY = state.y;
                state.y += state.velocity;
                state.velocity -= 2;
                if (state.velocity < 0) {
                    for (var index = deal.platforms.length - 1; index >= 0; index--) {
                        var platform = deal.platforms[index];
                        if (state.broken[index] || previousY < platform.y || state.y > platform.y) { continue; }
                        var px = platform.x;
                        if (platform.kind === 1) {
                            var phase = (Math.floor(t / 20) + platform.phase) % 120;
                            px += phase < 60 ? phase - 30 : 90 - phase;
                        }
                        if (Math.abs(state.x - px) > 130) { continue; }
                        state.y = platform.y;
                        state.lastBounce = t;
                        state.lastPlatform = index;
                        state.velocity = platform.kind === 3 ? deal.bounceVelocity + 10 : (platform.kind === 4 ? deal.bounceVelocity + 6 : deal.bounceVelocity);
                        if (platform.kind === 2) { state.broken[index] = true; }
                        if (!state.visited[index] && index > 0) {
                            state.visited[index] = true;
                            state.cleared++;
                            state.stars += platform.button;
                        }
                        break;
                    }
                }
                state.height = Math.max(state.height, state.y);
                state.runMs = t;
                if (state.height >= deal.targetHeight) { state.won = 1; }
                else if (state.y < state.height - 900 || state.y < -150) { state.hit = 1; }
            }
            return state;
        }
        function stats() {
            return {cleared: state.cleared, stars: state.stars, hit: state.hit,
                units: state.cleared + 2 * state.stars, runMs: state.runMs,
                height: state.height, won: state.won};
        }
        return {state: state, advance: advance, stats: stats};
    }
    function replay(deal, journal, elapsed) {
        var simulation = create(deal, journal);
        simulation.advance(elapsed);
        return simulation.stats();
    }
    return {create: create, replay: replay};
}));
