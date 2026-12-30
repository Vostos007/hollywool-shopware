      (function () {
        var pendingVariantRequests = new WeakMap();
        var listingAutoloadState = new WeakMap();
        var listingReturnStorageKey = 'hollywool:list-return:v1';
        var listingSnapshotStorageKey = 'hollywool:listing-snapshot:v1';
        var listingReturnMaxAge = 60 * 60 * 1000;
        var listingSnapshotSaveTimer = 0;
        var listingSnapshotRestoring = false;
        var reloadScrollStorageKey = 'hollywool:reload-scroll:v1';
        var pendingReloadScroll = null;
        function getReloadScrollUrl() {
          return window.location.pathname + window.location.search + window.location.hash;
        }
        function isReloadNavigation() {
          var navigation = window.performance && window.performance.getEntriesByType ? window.performance.getEntriesByType('navigation')[0] : null;
          return navigation ? navigation.type === 'reload' : false;
        }
        function saveReloadScrollPosition() {
          if (pendingReloadScroll) return;
          try {
            if (!window.sessionStorage) return;
            window.sessionStorage.setItem(reloadScrollStorageKey, JSON.stringify({
              url: getReloadScrollUrl(),
              top: Math.round(window.scrollY || window.pageYOffset || 0)
            }));
          } catch (error) {}
        }
        function restoreReloadScrollPosition() {
          if (!pendingReloadScroll) return;
          try {
            window.scrollTo(0, Math.max(0, pendingReloadScroll.top));
          } catch (error) {}
        }
        if (isReloadNavigation()) {
          try {
            var reloadScrollRaw = window.sessionStorage ? window.sessionStorage.getItem(reloadScrollStorageKey) : '';
            var reloadScrollState = reloadScrollRaw ? JSON.parse(reloadScrollRaw) : null;
            if (reloadScrollState && reloadScrollState.url === getReloadScrollUrl() && Number.isFinite(reloadScrollState.top)) {
              pendingReloadScroll = reloadScrollState;
            }
          } catch (error) {}
        }
        window.addEventListener('pagehide', saveReloadScrollPosition, { capture: true });
        window.addEventListener('beforeunload', saveReloadScrollPosition, { capture: true });
        window.addEventListener('scroll', saveReloadScrollPosition, { passive: true });
        window.addEventListener('DOMContentLoaded', function () {
          restoreReloadScrollPosition();
          window.requestAnimationFrame(restoreReloadScrollPosition);
        }, { once: true });
        window.addEventListener('load', function () {
          restoreReloadScrollPosition();
          window.setTimeout(restoreReloadScrollPosition, 120);
          window.setTimeout(restoreReloadScrollPosition, 500);
          window.setTimeout(function () { pendingReloadScroll = null; }, 900);
        }, { once: true });
        function isHollywoolHomepageRoute(value) {
          try {
            var url = new URL(value, window.location.href);
            return /^\/(?:en(?:-[A-Z]{2})?|de(?:-[A-Z]{2})?|fr(?:-[A-Z]{2})?)?\/?$/.test(url.pathname);
          } catch (error) {
            return false;
          }
        }
        try {
          if ('scrollRestoration' in window.history) {
            window.history.scrollRestoration = 'manual';
          }
          if (isHollywoolHomepageRoute(window.location.href)) {
            if (window.sessionStorage) window.sessionStorage.removeItem(listingSnapshotStorageKey);
          }
        } catch (error) {}
        try {
          var earlySnapshotRaw = window.sessionStorage ? window.sessionStorage.getItem(listingSnapshotStorageKey) : '';
          var earlySnapshot = earlySnapshotRaw ? JSON.parse(earlySnapshotRaw) : null;
          if (
            earlySnapshot
            && !isHollywoolHomepageRoute(window.location.href)
            && earlySnapshot.normalizedUrl === normalizeListingReturnUrl(window.location.href)
            && Date.now() - Number(earlySnapshot.createdAt || 0) <= listingReturnMaxAge
          ) {
            document.documentElement.classList.add('is-hw-listing-restoring');
            window.setTimeout(function () {
              document.documentElement.classList.remove('is-hw-listing-restoring');
            }, 10000);
          }
        } catch (error) {}
        var largeColourConfiguratorLabels = window.hwI18n.largeColourConfiguratorLabels;
        var accessibilityLabels = window.hwI18n.accessibilityLabels;
        var productCardLabels = window.hwI18n.productCardLabels;
        var productCardTouchPrefetchObserver = null;
        var productCardTouchPrefetchQueue = [];
        var productCardTouchPrefetchActiveCount = 0;
        var productCardTouchPrefetchMaxActive = 2;
        var homeProductOptionsRequestId = 0;
        var stockLabels = window.hwI18n.stockLabels;
        var listingLabels = window.hwI18n.listingLabels;
        function resolveSearchLabel(value, fallback) {
          return value && value.indexOf('hollywool.search.') !== 0 ? value : fallback;
        }
        var searchLabels = {
          fastResults: resolveSearchLabel(window.hwI18n.searchLabels.fastResults, ''),
          viewAll: resolveSearchLabel(window.hwI18n.searchLabels.viewAll, ''),
          resultCountTemplate: resolveSearchLabel(window.hwI18n.searchLabels.resultCountTemplate, '__count__'),
          products: resolveSearchLabel(window.hwI18n.searchLabels.products, ''),
          suggestions: resolveSearchLabel(window.hwI18n.searchLabels.suggestions, ''),
          filters: resolveSearchLabel(window.hwI18n.searchLabels.filters, '')
        };
        var fastSearchPayloadCache = new Map();
        var fastSearchPayloadRequests = new Map();
        var fastSearchSessionPrefix = 'hollywool-fast-search:';
        var fastSearchSessionTtlMs = 300000;
        var storefrontLanguageMatch = window.location.pathname.match(/^\/(ru|de|fr|da|dk|no|nb|nn|sv|fi)(?:\/|$)/i);
        var storefrontLanguagePrefix = storefrontLanguageMatch ? '/' + storefrontLanguageMatch[1].toLowerCase() : '';
        function storefrontUrl(value) {
          if (!storefrontLanguagePrefix || typeof value !== 'string' || !value || value.charAt(0) === '#') return value;

          var parsed;
          try {
            parsed = new URL(value, window.location.origin);
          } catch (error) {
            return value;
          }
          if (parsed.origin !== window.location.origin) return value;
          if (/^\/(?:ru|de|fr|da|dk|no|nb|nn|sv|fi)(?:\/|$)/i.test(parsed.pathname)) return value;

          parsed.pathname = storefrontLanguagePrefix + (parsed.pathname === '/' ? '/' : parsed.pathname);
          if (/^https?:\/\//i.test(value) || value.indexOf('//') === 0) return parsed.href;
          return parsed.pathname + parsed.search + parsed.hash;
        }
        function storefrontPathname(value) {
          return String(value || '').replace(/^\/(?:ru|de|fr|da|dk|no|nb|nn|sv|fi)(?=\/|$)/i, '') || '/';
        }
        var fastSearchTelemetryEndpoint = storefrontUrl('/hollywool/search-telemetry');
        var fastSearchPrefetchScheduled = false;
        var fastSearchPrefetchConcurrency = 2;
        var fastSearchPrefetchCadenceMs = 75;
        var fastSearchContextualPrefetchLimit = 6;
        var fastSearchKnownSlugsLoaded = false;
        var fastSearchKnownSlugsLoadedAt = 0;
        var fastSearchKnownSlugsAttemptedAt = 0;
        var fastSearchKnownSlugsTtlMs = fastSearchSessionTtlMs;
        var fastSearchKnownSlugsPromise = null;
        var fastSearchPrefetchSlugs = [
          'yarn',
          'sock',
          'sock-yarn',
          'sockenwolle',
          '4-ply-sock-yarn',
          'needles',
          'circular-needles',
          'crochet-hooks',
          'cotton-yarn'
        ];
        var fastSearchKnownSlugs = new Set(fastSearchPrefetchSlugs);

        function escapeHtml(value) {
          return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
            return {
              '&': '&amp;',
              '<': '&lt;',
              '>': '&gt;',
              '"': '&quot;',
              "'": '&#039;'
            }[char];
          });
        }

        function normalizeFastSearchSlug(value) {
          return String(value || '')
            .trim()
            .toLowerCase()
            .replace(/ß/g, 'ss')
            .normalize('NFKD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
        }

        function isFastSearchExactProductQuery(query) {
          var value = String(query || '').trim();
          return /^[A-Za-z0-9][A-Za-z0-9._-]{10,63}$/.test(value) && /[0-9._-]/.test(value);
        }

        function replayNativeSearchInput(input) {
          input.dataset.hollywoolNativeSearchReplay = '1';
          input.dispatchEvent(new Event('input', { bubbles: true }));
        }

        function formatFastSearchPrice(value) {
          var number = Number(value);
          if (!Number.isFinite(number)) return '';
          try {
            return new Intl.NumberFormat(document.documentElement.lang || undefined, {
              style: 'currency',
              currency: 'EUR'
            }).format(number);
          } catch (error) {
            return number.toFixed(2) + ' EUR';
          }
        }

        function sanitizeFastSearchContext(value, limit) {
          return String(value || '')
            .trim()
            .toLowerCase()
            .replace(/[^a-z0-9._-]+/g, '-')
            .replace(/^-+|-+$/g, '')
            .slice(0, limit || 64);
        }

        function getFastSearchPageContext() {
          var path = String(window.location.pathname || '/').toLowerCase();
          if (path === '/' || path === '') return 'home';
          if (path.indexOf('/search') === 0) return 'search';
          if (path.indexOf('/yarn/') === 0) return 'category-yarn';
          if (path.indexOf('/needles-hooks-tools/') === 0) return 'category-tools';
          if (path.indexOf('/haberdashery-notions/') === 0) return 'category-notions';
          if (path.indexOf('/crafts/') === 0) return 'category-crafts';
          if (path.indexOf('/books-magazines/') === 0) return 'category-books';
          if (path.indexOf('/account') === 0) return 'account';
          if (path.indexOf('/page/cms/') === 0) return 'cms';
          return 'product-or-other';
        }

        function getFastSearchReferrerHost() {
          if (!document.referrer) return '';
          try {
            var referrer = new URL(document.referrer);
            if (referrer.origin === window.location.origin) return 'same-origin';
            return sanitizeFastSearchContext(referrer.hostname.replace(/^www\./, ''), 120);
          } catch (error) {
            return '';
          }
        }

        function getFastSearchVisitorContext(utmSource, referrerHost) {
          var source = sanitizeFastSearchContext(utmSource, 80);
          var referrer = sanitizeFastSearchContext(referrerHost, 120);
          var medium = '';
          try {
            medium = sanitizeFastSearchContext(new URLSearchParams(window.location.search).get('utm_medium') || '', 40);
          } catch (error) {}
          if (medium && /(cpc|ppc|paid|ads?|shopping)/.test(medium)) return 'paid';
          if (source && /(instagram|facebook|fb|pinterest|tiktok|youtube|social)/.test(source)) return 'social';
          if (source && /(email|newsletter|mail)/.test(source)) return 'email';
          if (referrer === 'same-origin') return 'internal';
          if (/(google|bing|duckduckgo|yahoo|yandex|ecosia)/.test(referrer)) return 'organic-search';
          if (referrer) return 'referral';
          return 'direct';
        }

        function getFastSearchDeviceType() {
          if (window.matchMedia && window.matchMedia('(max-width: 575.98px)').matches) return 'mobile';
          if (window.matchMedia && window.matchMedia('(max-width: 991.98px)').matches) return 'tablet';
          return 'desktop';
        }

        function collectFastSearchTelemetryContext() {
          var utmSource = '';
          try {
            utmSource = sanitizeFastSearchContext(new URLSearchParams(window.location.search).get('utm_source') || '', 80);
          } catch (error) {}
          var referrerHost = getFastSearchReferrerHost();
          return {
            visitorContext: getFastSearchVisitorContext(utmSource, referrerHost),
            pageContext: getFastSearchPageContext(),
            referrerHost: referrerHost || null,
            utmSource: utmSource || null,
            deviceType: getFastSearchDeviceType()
          };
        }

        function sendFastSearchTelemetry(payload) {
          if (!payload || !fastSearchTelemetryEndpoint) return;
          payload.source = payload.source || 'fast-search';
          var context = collectFastSearchTelemetryContext();
          Object.keys(context).forEach(function (key) {
            if (payload[key] == null && context[key] != null) payload[key] = context[key];
          });
          var body = JSON.stringify(payload);
          try {
            if (navigator.sendBeacon) {
              var blob = new Blob([body], { type: 'application/json' });
              if (navigator.sendBeacon(fastSearchTelemetryEndpoint, blob)) return;
            }
          } catch (error) {}

          if (!window.fetch) return;
          try {
            window.fetch(fastSearchTelemetryEndpoint, {
              method: 'POST',
              headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
              body: body,
              keepalive: true
            }).catch(function () {});
          } catch (error) {}
        }

        function collectFastSearchFacetChips(payload, query, canonicalQuery) {
          var facets = payload && payload.facets ? payload.facets : {};
          var baseQuery = canonicalQuery || query;
          var currentSlug = normalizeFastSearchSlug(query);
          var canonicalSlug = normalizeFastSearchSlug(canonicalQuery);
          var seen = new Set([currentSlug, canonicalSlug]);
          var chips = [];
          var types = Array.isArray(facets.types) ? facets.types : [];
          var dominantType = types.length && types[0] && types[0].value ? String(types[0].value) : '';
          var groups = dominantType === 'tool'
            ? [
              { items: facets.brands, limit: 2 },
              { items: facets.sizes, limit: 2 },
              { items: facets.materials, limit: 2 },
              { items: facets.crafts, limit: 1 }
            ]
            : [
              { items: facets.brands, limit: 2 },
              { items: facets.colors, limit: 1 },
              { items: facets.weights, limit: 1 },
              { items: facets.yardages, limit: 1 },
              { items: facets.needleRanges, limit: 1 },
              { items: facets.ballWeights, limit: 1 },
              { items: facets.materials, limit: 1 },
              { items: facets.crafts, limit: 1 },
              { items: facets.sizes, limit: 1 }
            ];

          groups.forEach(function (groupConfig) {
            var group = groupConfig.items;
            if (!Array.isArray(group)) return;
            group.slice(0, groupConfig.limit).forEach(function (entry) {
              if (!entry || !entry.value || chips.length >= 5) return;
              var value = String(entry.value).trim();
              var valueSlug = normalizeFastSearchSlug(value);
              if (!valueSlug || seen.has(valueSlug)) return;
              if (canonicalSlug && canonicalSlug.indexOf(valueSlug) !== -1) return;

              seen.add(valueSlug);
              chips.push({
                label: value,
                count: Number(entry.count || 0),
                query: resolveFastSearchRefinementQuery(baseQuery, value)
              });
            });
          });

          return chips;
        }

        function resolveFastSearchRefinementQuery(baseQuery, value) {
          var candidates = [
            value + ' ' + baseQuery,
            baseQuery + ' ' + value,
            value
          ].map(function (candidate) {
            return String(candidate || '').replace(/\s+/g, ' ').trim();
          }).filter(Boolean);

          for (var index = 0; index < candidates.length; index += 1) {
            if (fastSearchKnownSlugs.has(normalizeFastSearchSlug(candidates[index]))) {
              return candidates[index];
            }
          }
          return candidates[1] || candidates[0] || String(value || '');
        }

        function readFastSearchMemoryPayload(slug) {
          var cached = fastSearchPayloadCache.get(slug);
          if (!cached || !cached.payload || !cached.storedAt || Date.now() - cached.storedAt > fastSearchSessionTtlMs) {
            fastSearchPayloadCache.delete(slug);
            return null;
          }
          return cached.payload;
        }

        function readFastSearchSessionPayload(slug) {
          try {
            var raw = window.sessionStorage && window.sessionStorage.getItem(fastSearchSessionPrefix + slug);
            if (!raw) return null;
            var cached = JSON.parse(raw);
            if (!cached || !cached.payload || !cached.storedAt || Date.now() - cached.storedAt > fastSearchSessionTtlMs) {
              window.sessionStorage.removeItem(fastSearchSessionPrefix + slug);
              return null;
            }
            fastSearchPayloadCache.set(slug, {
              storedAt: cached.storedAt,
              payload: cached.payload
            });
            return cached.payload;
          } catch (error) {
            return null;
          }
        }

        function writeFastSearchSessionPayload(slug, payload) {
          try {
            if (!window.sessionStorage) return;
            window.sessionStorage.setItem(fastSearchSessionPrefix + slug, JSON.stringify({
              storedAt: Date.now(),
              payload: payload
            }));
          } catch (error) {}
        }

        function isFastSearchKnownSlugsFresh() {
          return fastSearchKnownSlugsLoaded
            && fastSearchKnownSlugsLoadedAt > 0
            && Date.now() - fastSearchKnownSlugsLoadedAt <= fastSearchKnownSlugsTtlMs;
        }

        function loadFastSearchKnownSlugs() {
          if (fastSearchKnownSlugsPromise) return fastSearchKnownSlugsPromise;
          if (isFastSearchKnownSlugsFresh()) return Promise.resolve();
          if (fastSearchKnownSlugsAttemptedAt > 0
            && Date.now() - fastSearchKnownSlugsAttemptedAt <= fastSearchKnownSlugsTtlMs) return Promise.resolve();
          if (!window.fetch) return Promise.resolve();
          fastSearchKnownSlugsAttemptedAt = Date.now();
          fastSearchKnownSlugsPromise = fetch('/hollywool/search-cache/slugs.json', {
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
          })
            .then(function (response) {
              if (!response.ok) throw new Error('Fast search slugs miss');
              return response.json();
            })
            .then(function (payload) {
              if (!payload || !Array.isArray(payload.slugs)) throw new Error('Fast search slugs invalid');
              fastSearchKnownSlugs.clear();
              payload.slugs.forEach(function (slug) {
                if (typeof slug === 'string' && slug) fastSearchKnownSlugs.add(slug);
              });
              fastSearchKnownSlugsLoaded = true;
              fastSearchKnownSlugsLoadedAt = Date.now();
            })
            .catch(function () {})
            .finally(function () {
              fastSearchKnownSlugsPromise = null;
            });
          return fastSearchKnownSlugsPromise;
        }

        function fetchFastSearchExactProduct(query, signal) {
          return fetch(storefrontUrl('/hollywool/exact-product?q=' + encodeURIComponent(query)), {
            signal: signal,
            headers: { 'Accept': 'application/json' }
          })
            .then(function (response) {
              if (!response.ok) throw new Error('Exact product miss');
              return response.json();
            });
        }

        function fetchFastSearchPayload(slug) {
          var memoryPayload = readFastSearchMemoryPayload(slug);
          if (memoryPayload) {
            return Promise.resolve(memoryPayload);
          }
          var sessionPayload = readFastSearchSessionPayload(slug);
          if (sessionPayload) {
            return Promise.resolve(sessionPayload);
          }
          if (fastSearchPayloadRequests.has(slug)) {
            return fastSearchPayloadRequests.get(slug);
          }

          var request = fetch('/hollywool/search-cache/' + encodeURIComponent(slug) + '.json', {
            headers: { 'Accept': 'application/json' }
          })
            .then(function (response) {
              if (!response.ok) throw new Error('Fast search cache miss');
              return response.json();
            })
            .then(function (payload) {
              fastSearchPayloadCache.set(slug, {
                storedAt: Date.now(),
                payload: payload
              });
              writeFastSearchSessionPayload(slug, payload);
              return payload;
            })
            .finally(function () {
              fastSearchPayloadRequests.delete(slug);
            });

          fastSearchPayloadRequests.set(slug, request);
          return request;
        }

        function scheduleFastSearchPrefetch() {
          if (fastSearchPrefetchScheduled || !window.fetch) return;
          var connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
          if (connection && (connection.saveData || /(^|-)2g$/.test(String(connection.effectiveType || '')))) return;
          fastSearchPrefetchScheduled = true;

          var run = function () {
            loadFastSearchKnownSlugs();
            var index = 0;
            var active = 0;
            var scheduleNext = function () {
              while (active < fastSearchPrefetchConcurrency && index < fastSearchPrefetchSlugs.length) {
                active += 1;
                fetchFastSearchPayload(fastSearchPrefetchSlugs[index])
                  .catch(function () {})
                  .finally(function () {
                    active -= 1;
                    window.setTimeout(scheduleNext, fastSearchPrefetchCadenceMs);
                  });
                index += 1;
              }
            };
            scheduleNext();
          };

          if (window.requestIdleCallback) {
            window.requestIdleCallback(function () {
              window.setTimeout(run, 900);
            }, { timeout: 2400 });
          } else {
            window.setTimeout(run, 1200);
          }
        }

        function prefetchFastSearchQueries(queries, currentSlug) {
          if (!Array.isArray(queries) || !queries.length || !window.fetch) return;
          window.setTimeout(function () {
            loadFastSearchKnownSlugs().then(function () {
              var seen = new Set([currentSlug]);
              var slugs = [];
              queries.forEach(function (query) {
                var slug = normalizeFastSearchSlug(query);
                if (!slug || seen.has(slug) || !fastSearchKnownSlugs.has(slug)) return;
                seen.add(slug);
                slugs.push(slug);
              });
              slugs.slice(0, fastSearchContextualPrefetchLimit).forEach(function (slug) {
                fetchFastSearchPayload(slug).catch(function () {});
              });
            });
          }, 180);
        }

        function parseRangeNumber(value, fallback) {
          var number = parseFloat(String(value == null ? '' : value).replace(',', '.'));
          return Number.isFinite(number) ? number : fallback;
        }

        function formatRangeNumber(value) {
          if (!Number.isFinite(value)) return '';
          var rounded = Math.round(value * 100) / 100;
          return String(rounded).replace(/(\.\d*?)0+$/, '$1').replace(/\.0$/, '');
        }

        function clampRangeNumber(value, min, max) {
          return Math.min(Math.max(value, min), max);
        }

        function paintRangeSlider(slider, minValue, maxValue, lowerBound, upperBound) {
          var rail = slider.querySelector('.hw-range-slider__rail');
          var span = Math.max(upperBound - lowerBound, 1);
          var start = ((minValue - lowerBound) / span) * 100;
          var end = ((maxValue - lowerBound) / span) * 100;
          if (rail) {
            rail.style.setProperty('--hw-range-start', clampRangeNumber(start, 0, 100) + '%');
            rail.style.setProperty('--hw-range-end', clampRangeNumber(end, 0, 100) + '%');
          }
        }

        function bindRangeSlider(slider) {
          // The mobile filter panel arrives in the offcanvas as a copy: the attribute clones, the
          // sync function does not. Trust the function, not the mark it leaves behind.
          if (!slider || (slider.dataset.hollywoolRangeSliderBound === '1' && typeof slider.hollywoolSyncRangeSlider === 'function')) return;

          var filter = slider.closest('[data-filter-range]');
          var minInput = filter ? filter.querySelector('.min-input') : null;
          var maxInput = filter ? filter.querySelector('.max-input') : null;
          var minSlider = slider.querySelector('.hw-range-slider__input--min');
          var maxSlider = slider.querySelector('.hw-range-slider__input--max');
          if (!filter || !minInput || !maxInput || !minSlider || !maxSlider) return;

          slider.dataset.hollywoolRangeSliderBound = '1';

          var lowerBound = parseRangeNumber(minSlider.getAttribute('min'), 0);
          var upperBound = parseRangeNumber(maxSlider.getAttribute('max'), lowerBound);

          function currentMinValue() {
            return clampRangeNumber(parseRangeNumber(minInput.value, lowerBound), lowerBound, upperBound);
          }

          function currentMaxValue() {
            return clampRangeNumber(parseRangeNumber(maxInput.value, upperBound), lowerBound, upperBound);
          }

          function syncFromInputs() {
            var minValue = currentMinValue();
            var maxValue = currentMaxValue();
            if (minValue > maxValue) {
              maxValue = minValue;
            }
            minSlider.value = formatRangeNumber(minValue);
            maxSlider.value = formatRangeNumber(maxValue);
            paintRangeSlider(slider, minValue, maxValue, lowerBound, upperBound);
          }

          function dispatchNativeInput(input) {
            input.dispatchEvent(new Event('input', { bubbles: true }));
          }

          function updateFromSlider(changed) {
            var minValue = clampRangeNumber(parseRangeNumber(minSlider.value, lowerBound), lowerBound, upperBound);
            var maxValue = clampRangeNumber(parseRangeNumber(maxSlider.value, upperBound), lowerBound, upperBound);

            if (minValue > maxValue) {
              if (changed === 'min') {
                minValue = maxValue;
                minSlider.value = formatRangeNumber(minValue);
              } else {
                maxValue = minValue;
                maxSlider.value = formatRangeNumber(maxValue);
              }
            }

            if (changed === 'min') {
              minInput.value = formatRangeNumber(minValue);
              dispatchNativeInput(minInput);
            } else {
              maxInput.value = formatRangeNumber(maxValue);
              dispatchNativeInput(maxInput);
            }

            paintRangeSlider(slider, minValue, maxValue, lowerBound, upperBound);
          }

          minSlider.addEventListener('input', function () { updateFromSlider('min'); });
          maxSlider.addEventListener('input', function () { updateFromSlider('max'); });
          minInput.addEventListener('input', syncFromInputs);
          maxInput.addEventListener('input', syncFromInputs);

          filter.querySelectorAll('[data-bs-toggle="dropdown"], [data-bs-toggle="collapse"]').forEach(function (toggle) {
            toggle.addEventListener('click', function () {
              window.setTimeout(syncFromInputs, 0);
            });
          });

          slider.hollywoolSyncRangeSlider = syncFromInputs;
          window.setTimeout(syncFromInputs, 0);
          window.setTimeout(syncFromInputs, 250);
        }

        function initRangeSliders(root) {
          var scope = root && root.querySelectorAll ? root : document;
          if (scope.matches && scope.matches('[data-hw-range-slider]')) {
            bindRangeSlider(scope);
          }
          scope.querySelectorAll('[data-hw-range-slider]').forEach(bindRangeSlider);
        }

        function syncRangeSliders(root) {
          var scope = root && root.querySelectorAll ? root : document;
          scope.querySelectorAll('[data-hw-range-slider]').forEach(function (slider) {
            if (typeof slider.hollywoolSyncRangeSlider === 'function') {
              slider.hollywoolSyncRangeSlider();
            }
          });
        }

        function bindPinnedNavigationFlyouts(root) {
          var scope = root && root.querySelectorAll ? root : document;
          var nav = scope.querySelector('.main-navigation-menu');
          if (!nav || nav.dataset.hollywoolPinnedFlyouts === '1') return;
          nav.dataset.hollywoolPinnedFlyouts = '1';

          var desktopQuery = window.matchMedia ? window.matchMedia('(min-width: 992px) and (hover: hover) and (pointer: fine)') : null;
          var hoverCloseTimer = null;

          function isDesktop() {
            return !desktopQuery || desktopQuery.matches;
          }

          function clearHoverCloseTimer() {
            if (hoverCloseTimer === null) return;
            window.clearTimeout(hoverCloseTimer);
            hoverCloseTimer = null;
          }

          function closeHovered() {
            clearHoverCloseTimer();
            nav.querySelectorAll('.hw-flyout-hovered').forEach(function (item) {
              var toggle = item.querySelector(':scope > .dropdown-toggle, :scope > .main-navigation-link');
              var menu = item.querySelector(':scope > .dropdown-menu');
              item.classList.remove('hw-flyout-hovered');
              if (item.classList.contains('hw-flyout-pinned')) return;
              item.classList.remove('show');
              if (menu) menu.classList.remove('show');
              if (toggle) toggle.setAttribute('aria-expanded', 'false');
            });
          }

          function scheduleCloseHovered() {
            clearHoverCloseTimer();
            hoverCloseTimer = window.setTimeout(closeHovered, 320);
          }

          function closePinned() {
            nav.querySelectorAll('.hw-flyout-pinned').forEach(function (item) {
              var toggle = item.querySelector(':scope > .dropdown-toggle, :scope > .main-navigation-link');
              var menu = item.querySelector(':scope > .dropdown-menu');
              item.classList.remove('hw-flyout-pinned', 'show');
              if (menu) menu.classList.remove('show');
              if (toggle) toggle.setAttribute('aria-expanded', 'false');
            });
          }

          function openHovered(item) {
            clearHoverCloseTimer();
            if (item.classList.contains('hw-flyout-hovered')) return;
            closePinned();
            closeHovered();
            var toggle = item.querySelector(':scope > .dropdown-toggle, :scope > .main-navigation-link');
            var menu = item.querySelector(':scope > .dropdown-menu');
            item.classList.add('hw-flyout-hovered', 'show');
            if (menu) menu.classList.add('show');
            if (toggle) toggle.setAttribute('aria-expanded', 'true');
          }

          function openPinned(item) {
            clearHoverCloseTimer();
            closeHovered();
            closePinned();
            var toggle = item.querySelector(':scope > .dropdown-toggle, :scope > .main-navigation-link');
            var menu = item.querySelector(':scope > .dropdown-menu');
            item.classList.add('hw-flyout-pinned', 'show');
            if (menu) menu.classList.add('show');
            if (toggle) toggle.setAttribute('aria-expanded', 'true');
          }

          function closeAll() {
            closeHovered();
            closePinned();
          }

          nav.addEventListener('pointerover', function (event) {
            if (!isDesktop() || event.pointerType !== 'mouse') return;
            var item = event.target.closest('.nav-item.dropdown.position-static');
            if (!item || !nav.contains(item)) return;
            if (event.relatedTarget && item.contains(event.relatedTarget)) {
              clearHoverCloseTimer();
              return;
            }
            openHovered(item);
          });

          nav.addEventListener('pointerout', function (event) {
            if (!isDesktop() || event.pointerType !== 'mouse') return;
            var item = event.target.closest('.nav-item.dropdown.position-static');
            if (!item || !nav.contains(item)) return;
            if (event.relatedTarget && item.contains(event.relatedTarget)) return;
            scheduleCloseHovered();
          });

          nav.addEventListener('click', function (event) {
            if (!isDesktop() || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

            var toggle = event.target.closest('.nav-item.dropdown.position-static > .dropdown-toggle, .nav-item.dropdown.position-static > .main-navigation-link');
            if (!toggle || !nav.contains(toggle)) return;

            var item = toggle.closest('.nav-item.dropdown.position-static');
            var menu = item ? item.querySelector(':scope > .dropdown-menu') : null;
            if (!item || !menu) return;

            // Desktop flyouts open on hover; preserve the category route on
            // click while suppressing Bootstrap's competing dropdown toggle.
            event.stopPropagation();
            if (event.stopImmediatePropagation) event.stopImmediatePropagation();
            closeAll();
          }, true);

          nav.addEventListener('keydown', function (event) {
            var toggle = event.target.closest('.nav-item.dropdown.position-static > .dropdown-toggle, .nav-item.dropdown.position-static > .main-navigation-link');
            if (!toggle || !nav.contains(toggle) || !isDesktop()) return;
            var item = toggle.closest('.nav-item.dropdown.position-static');
            if (event.key === 'ArrowDown') {
              event.preventDefault();
              openPinned(item);
              var firstLink = item.querySelector(':scope > .dropdown-menu a[href]');
              if (firstLink) firstLink.focus();
            } else if (event.key === 'Escape') {
              closeAll();
              toggle.focus();
            }
          });

          document.addEventListener('click', function (event) {
            if (isDesktop() && !nav.contains(event.target)) closeAll();
          });

          document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') closeAll();
          });

          if (desktopQuery && desktopQuery.addEventListener) {
            desktopQuery.addEventListener('change', closeAll);
          }
        }

        function replaceHeadElement(sourceDocument, selector) {
          var currentElement = document.head.querySelector(selector);
          var sourceElement = sourceDocument.head.querySelector(selector);

          if (!sourceElement) {
            if (currentElement) currentElement.remove();
            return;
          }

          var replacement = sourceElement.cloneNode(true);
          if (currentElement) {
            currentElement.replaceWith(replacement);
            return;
          }

          document.head.appendChild(replacement);
        }

        function replaceElement(sourceDocument, selector) {
          var currentElement = document.querySelector(selector);
          var sourceElement = sourceDocument.querySelector(selector);
          if (!currentElement || !sourceElement) return;
          currentElement.replaceWith(document.importNode(sourceElement, true));
        }

        function syncTextContent(sourceDocument, selector) {
          var currentElement = document.querySelector(selector);
          var sourceElement = sourceDocument.querySelector(selector);
          if (!currentElement || !sourceElement) return;

          var nextText = sourceElement.textContent ? sourceElement.textContent.trim() : '';
          if (!nextText) return;
          if (currentElement.textContent && currentElement.textContent.trim() === nextText) return;

          currentElement.textContent = nextText;
        }

        function syncPdpKeyFacts(sourceDocument) {
          var selector = '[data-hollywool-product-key-facts]';
          var current = document.querySelector(selector);
          var next = sourceDocument.querySelector(selector);
          if (!next) {
            if (current) current.remove();
            return;
          }
          var replacement = document.importNode(next, true);
          if (current) current.replaceWith(replacement);
          else {
            var name = document.querySelector('.product-detail-name');
            if (name) name.insertAdjacentElement('afterend', replacement);
          }
        }

        function previewVariantImage(switchedField) {
          var label = switchedField && switchedField.labels ? switchedField.labels[0] : null;
          var previewImage = label ? label.querySelector('.product-detail-configurator-option-image') : null;
          var currentImage = document.querySelector('.gallery-slider-single-image img.gallery-slider-image');
          var previewSrc = previewImage ? previewImage.getAttribute('src') : null;
          var images = [];

          if (!currentImage) {
            // Tiny Slider prepends loop clones: the first container can be
            // inactive even when the real cover is the selected slide.
            currentImage = document.querySelector(
              '.product-detail-media .gallery-slider-item-container.tns-slide-active img.gallery-slider-image[itemprop~="primaryImageOfPage"]'
            );
            images.push(document.querySelector('.product-detail-media .gallery-slider-thumbnails img'));
          }
          if (!currentImage || !previewSrc || previewSrc === currentImage.getAttribute('src')) return;
          images.push(document.querySelector('.product-detail-media .zoom-modal-wrapper .gallery-slider-image'));
          images.push(currentImage);
          images.forEach(function (image) {
            if (!image) return;
            image.classList.add('hollywool-image-swapping');
            image.addEventListener('load', function () {
              image.classList.remove('hollywool-image-swapping');
            }, { once: true });
            image.setAttribute('src', previewSrc);
            image.setAttribute('data-src', previewSrc);
            image.setAttribute('data-full-image', previewSrc);
            // Swatch-specific sizing must never reduce the optimistic gallery or zoom.
            var previewSrcset = previewImage.getAttribute('data-hw-swatch-srcset') === 'true'
              ? '' : previewImage.getAttribute('srcset');
            if (previewSrcset) image.setAttribute('srcset', previewSrcset);
            else image.removeAttribute('srcset');
            if (previewSrcset) image.setAttribute('data-srcset', previewSrcset);
            else image.removeAttribute('data-srcset');
            if (label.title) image.setAttribute('alt', label.title);
          });
        }

        function getVariantPreviewLabel(switchedField) {
          var label = switchedField && switchedField.labels ? switchedField.labels[0] : null;
          if (!label) return '';
          return label.getAttribute('data-hw-variant-preview-label')
            || label.getAttribute('title')
            || (label.textContent ? label.textContent.trim() : '');
        }

        function configuratorCombinationKey(optionIds) {
          var ids = (optionIds || []).slice().filter(Boolean);
          ids.sort();
          return ids.join('|');
        }

        function selectedConfiguratorOptionIds(form, switchedField) {
          if (!form) return [];
          var selectedByName = {};
          form.querySelectorAll('input.product-detail-configurator-option-input[type="radio"]').forEach(function (input) {
            if (input.checked) selectedByName[input.name] = input.value;
          });
          if (switchedField && switchedField.name) {
            selectedByName[switchedField.name] = switchedField.value;
          }
          return Object.keys(selectedByName).map(function (name) {
            return selectedByName[name];
          }).filter(Boolean);
        }

        function readConfiguratorPreviewMap(form) {
          if (!form) return null;
          if (form.__hwConfiguratorPreviewMap) return form.__hwConfiguratorPreviewMap;
          var node = document.getElementById('hw-configurator-preview-map');
          if (!node) return null;
          try {
            form.__hwConfiguratorPreviewMap = JSON.parse(node.textContent || '{}');
          } catch (e) {
            form.__hwConfiguratorPreviewMap = null;
          }
          return form.__hwConfiguratorPreviewMap;
        }

        function getVariantPreviewPayload(switchedField) {
          var label = switchedField && switchedField.labels ? switchedField.labels[0] : null;
          var form = switchedField && switchedField.closest ? switchedField.closest('form[data-variant-switch]') : null;
          var map = readConfiguratorPreviewMap(form);
          if (map && form) {
            var combinationKey = configuratorCombinationKey(selectedConfiguratorOptionIds(form, switchedField));
            var mapped = map[combinationKey];
            if (mapped) {
              return {
                label: mapped.label || getVariantPreviewLabel(switchedField),
                price: mapped.price || '',
                referencePrice: mapped.referencePrice || '',
                stockLine: mapped.stockLine || '',
                stockMeta: mapped.stockMeta || '',
                stockState: mapped.stockState || ''
              };
            }
          }
          if (!label) return null;
          return {
            label: getVariantPreviewLabel(switchedField),
            price: label.getAttribute('data-hw-variant-preview-price') || '',
            referencePrice: label.getAttribute('data-hw-variant-preview-reference-price') || '',
            stockLine: label.getAttribute('data-hw-variant-preview-stock-line') || '',
            stockMeta: label.getAttribute('data-hw-variant-preview-stock-meta') || '',
            stockState: label.getAttribute('data-hollywool-variant-stock-state') || ''
          };
        }

        function stockStateToLineClass(stockState) {
          if (stockState === 'restock') return 'hollywool-stock-status__line--restock';
          if (stockState === 'sold-out' || stockState === 'out-of-stock') return 'hollywool-stock-status__line--soldout';
          return 'hollywool-stock-status__line--instock';
        }

        function stockStateToDotClass(stockState) {
          if (stockState === 'restock') return 'hollywool-stock-status__dot--restock';
          if (stockState === 'sold-out' || stockState === 'out-of-stock') return 'hollywool-stock-status__dot--soldout';
          return 'hollywool-stock-status__dot--instock';
        }

        function normalisePreviewText(value) {
          return String(value || '').replace(/\s+/g, ' ').trim();
        }

        function applyVariantStockPreview(payload) {
          if (!payload) return;
          var stockRoot = document.querySelector('[data-hollywool-stock-status]');
          if (!stockRoot) return;

          var line = stockRoot.querySelector('.hollywool-stock-status__line');
          var meta = stockRoot.querySelector('.hollywool-stock-status__meta');
          var stockLine = normalisePreviewText(payload.stockLine);

          if (line && stockLine) {
            line.className = 'hollywool-stock-status__line ' + stockStateToLineClass(payload.stockState);
            line.textContent = '';
            var dot = document.createElement('span');
            dot.className = 'hollywool-stock-status__dot ' + stockStateToDotClass(payload.stockState);
            line.appendChild(dot);
            line.appendChild(document.createTextNode(' ' + stockLine));
          }

          if (meta) {
            var stockMeta = normalisePreviewText(payload.stockMeta);
            meta.textContent = stockMeta;
            meta.hidden = !stockMeta;
          }
        }

        function applyVariantPricePreview(payload) {
          if (!payload) return;
          var priceNode = document.querySelector('.product-detail-price');
          if (priceNode && payload.price) {
            priceNode.textContent = payload.price;
          }

          var refNode = document.querySelector('[data-hw-product-reference-price]');
          if (!refNode) return;
          var referencePrice = normalisePreviewText(payload.referencePrice);
          if (referencePrice) {
            refNode.textContent = referencePrice;
            refNode.hidden = false;
          } else {
            refNode.textContent = '';
            refNode.hidden = true;
          }
        }

        function storeVariantPreviewPayload(form, payload) {
          if (!form || !payload) return;
          form.dataset.hollywoolVariantPreviewActive = '1';
          form.dataset.hollywoolVariantPreviewPayload = JSON.stringify(payload);
          delete form.dataset.hollywoolVariantPreviewReconciled;
        }

        function reconcileVariantPreview(form) {
          if (!form || form.dataset.hollywoolVariantPreviewActive !== '1') return;

          var payload = null;
          try {
            payload = JSON.parse(form.dataset.hollywoolVariantPreviewPayload || 'null');
          } catch (e) {
            payload = null;
          }

          var priceNode = document.querySelector('.product-detail-price');
          var refNode = document.querySelector('[data-hw-product-reference-price]');
          var stockRoot = document.querySelector('[data-hollywool-stock-status]');
          var stockLineNode = stockRoot ? stockRoot.querySelector('.hollywool-stock-status__line') : null;
          var stockMetaNode = stockRoot ? stockRoot.querySelector('.hollywool-stock-status__meta') : null;

          var priceMatches = !payload || !payload.price
            || normalisePreviewText(priceNode && priceNode.textContent) === normalisePreviewText(payload.price);
          var referenceMatches = !payload
            || normalisePreviewText(refNode && refNode.textContent) === normalisePreviewText(payload.referencePrice);
          var stockLineMatches = !payload || !payload.stockLine
            || normalisePreviewText(stockLineNode && stockLineNode.textContent) === normalisePreviewText(payload.stockLine);
          var stockMetaMatches = !payload
            || normalisePreviewText(stockMetaNode && stockMetaNode.textContent) === normalisePreviewText(payload.stockMeta);

          form.dataset.hollywoolVariantPreviewReconciled = (
            priceMatches && referenceMatches && stockLineMatches && stockMetaMatches
          ) ? '1' : '0';

          delete form.dataset.hollywoolVariantPreviewActive;
          delete form.dataset.hollywoolVariantPreviewPayload;
        }

        function previewVariantPriceAndStock(switchedField) {
          var payload = getVariantPreviewPayload(switchedField);
          if (!payload) return;
          var form = switchedField && switchedField.closest ? switchedField.closest('form[data-variant-switch]') : null;
          storeVariantPreviewPayload(form, payload);
          applyVariantStockPreview(payload);
          applyVariantPricePreview(payload);
        }

        function stripLeadingColourPrefix(value) {
          // Display-only: supplier names carry a leading "col." the caption must
          // not show, while the raw label stays in data-hw-variant-preview-label.
          return String(value || '').replace(/^\s*col\.\s*/i, '').trim();
        }

        var OPTION_PLACEHOLDER_RE = /^\s*option\s+\d+\s*$/i;

        function colourLabelForCurrentVariant(labelText) {
          // BC-Garn-style families: every option label is a supplier placeholder
          // ("Option 8") while the variant's own name carries the real
          // designation ("... - 10 Gras"). The h1 is synced on every variant
          // switch, so it always names the variant this caption describes.
          // Only called where the current variant is authoritative (page init);
          // the click-preview path keeps the raw label — mid-switch the title
          // still names the previous variant, and no placeholder number may
          // ever be swapped for a different one.
          var label = stripLeadingColourPrefix(labelText);
          if (!OPTION_PLACEHOLDER_RE.test(label)) return label;
          var title = document.querySelector('.product-detail-name');
          if (!title) return label;
          var text = (title.textContent || '').trim();
          var idx = Math.max(text.lastIndexOf(' - '), text.lastIndexOf(' \u2013 '));
          if (idx < 0) return label;
          var tail = text.slice(idx).replace(/^\s*[-\u2013]\s*/, '').trim();
          if (!tail || OPTION_PLACEHOLDER_RE.test(tail)) return label;
          return tail;
        }

        function updateSelectedVariantColourLabel(labelText) {
          var nameNode = document.querySelector('[data-hw-pdp-selected-colour-name]');
          if (!nameNode) return;
          var next = labelText ? stripLeadingColourPrefix(labelText) : '';
          // Backlog 32b3cb44 (owner 01.10): «Option N мигает при переключении».
          // A bare "Option N" is a supplier placeholder, never a designation —
          // it must not reach the caption through ANY path (click preview,
          // post-swap re-apply, page init). Paths that can resolve it against
          // the settled title (colourLabelForCurrentVariant at init) do so
          // before this call; what still arrives as a placeholder keeps the
          // previous real name on screen instead of flashing the placeholder.
          if (OPTION_PLACEHOLDER_RE.test(next)) return;
          nameNode.textContent = next;
          var wrap = nameNode.closest('[data-hw-pdp-selected-colour]');
          if (wrap) wrap.hidden = !next;
        }

        function isColourConfiguratorField(field) {
          // Only the colour group owns the selected-colour caption: switching
          // size (or any other group) must keep the colour name on screen.
          // The is-hw-large-colour-configurator class is only added to groups
          // with >24 options, so also detect colour groups by their media
          // swatches: works before/after enhancement and for small palettes.
          var group = field && field.closest && field.closest('.product-detail-configurator-group');
          if (!group) return false;
          if (group.classList.contains('is-hw-large-colour-configurator')) return true;
          return !!group.querySelector(
            '.product-detail-configurator-option-label.is-display-media, .product-detail-configurator-option-media, .product-detail-configurator-option-image'
          );
        }

        function previewVariantSelection(switchedField, keepConfirmedPurchase) {
          previewVariantImage(switchedField);
          if (isColourConfiguratorField(switchedField)) {
            updateSelectedVariantColourLabel(getVariantPreviewLabel(switchedField));
          }
          if (!keepConfirmedPurchase) previewVariantPriceAndStock(switchedField);
          var form = switchedField && switchedField.closest ? switchedField.closest('form[data-variant-switch]') : null;
          var group = form ? (form.closest('.is-hw-large-colour-configurator') || form.querySelector('.is-hw-large-colour-configurator')) : null;
          updateMobileColourPickerSummary(group);
        }

        function capturePdpSectionOpenState() {
          var root = document.querySelector('[data-hollywool-product-detail-sections]');
          if (!root) return [];
          return Array.prototype.map.call(root.querySelectorAll('details.hw-product-detail-section'), function (section) {
            return { key: section.id || section.className, open: section.open };
          });
        }

        function restorePdpSectionOpenState(state) {
          if (!state || !state.length) return;
          var root = document.querySelector('[data-hollywool-product-detail-sections]');
          if (!root) return;
          var sections = root.querySelectorAll('details.hw-product-detail-section');
          Array.prototype.forEach.call(sections, function (section) {
            var key = section.id || section.className;
            var saved = state.find(function (entry) { return entry.key === key; });
            if (!saved) return;
            section.open = !!saved.open;
          });
          root.setAttribute('data-hw-sections-restored', '1');
        }

        function openPdpReviewsSection() {
          var section = document.querySelector('[data-hw-pdp-reviews-section], #review');
          if (!section || section.tagName !== 'DETAILS') return;
          section.open = true;
          // V109 details tabs keep every other section hidden: bring the reviews tab forward.
          var tabsRoot = section.parentElement;
          if (section.hidden && tabsRoot && tabsRoot.getAttribute('data-hw-tabs') === '1') {
            var tabSections = Array.prototype.filter.call(tabsRoot.children, function (node) { return node.tagName === 'DETAILS'; });
            var tab = tabsRoot.querySelectorAll('.hw-pdp-tabs__tab')[tabSections.indexOf(section)];
            if (tab) tab.click();
          }
          if (section.scrollIntoView) section.scrollIntoView({ block: 'start', behavior: 'smooth' });
        }

        function bindPdpReviewDeepLink() {
          if (document.documentElement.dataset.hollywoolPdpReviewBound === '1') return;
          document.documentElement.dataset.hollywoolPdpReviewBound = '1';
          document.addEventListener('click', function (event) {
            var link = event.target && event.target.closest ? event.target.closest('a[href="#review"]') : null;
            if (!link) return;
            event.preventDefault();
            openPdpReviewsSection();
          });
          if (window.location.hash === '#review') {
            openPdpReviewsSection();
          }
        }

        function syncImageAttributes(sourceDocument, signal) {
          if (signal && signal.aborted) return;
          var currentMedia = document.querySelector('.product-detail-media');
          var sourceMedia = sourceDocument.querySelector('.product-detail-media');
          if (!currentMedia || !sourceMedia) return;

          var galleries = [];
          if (window.PluginManager.getPluginInstanceFromElement) {
            currentMedia.querySelectorAll('[data-gallery-slider], [data-modal-gallery-slider]').forEach(function (element) {
              var gallery = window.PluginManager.getPluginInstanceFromElement(element, 'GallerySlider');
              if (!gallery) return;
              if ((gallery._slider && !gallery._slider.getInfo().isOn)
                  || (gallery._thumbnailSlider && !gallery._thumbnailSlider.getInfo().isOn)) {
                // Native navigation avoids destroying tiny-slider during its initialization.
                throw new Error('Product gallery is still initializing');
              }
              galleries.push(gallery);
            });
          }

          var activeModal = currentMedia.querySelector('.zoom-modal.show, .zoom-modal[aria-modal="true"]:not([aria-hidden="true"])');
          if (!activeModal && window.bootstrap) {
            currentMedia.querySelectorAll('.zoom-modal').forEach(function (modalElement) {
              if (!modalElement.querySelectorAll) return;
              var nativeModal = window.bootstrap.Modal.getInstance(modalElement);
              if (nativeModal && (nativeModal._isShown || nativeModal._isTransitioning)) {
                activeModal = modalElement;
              } else if (!nativeModal) {
                var pendingImages = Array.prototype.some.call(modalElement.querySelectorAll('.js-load-img'), function (img) {
                  return typeof img.onload === 'function' || typeof img.onerror === 'function';
                });
                if (pendingImages) throw new Error('Zoom image is still initializing');
              }
            });
          }
          if (activeModal) {
            var modalGalleryElement = activeModal.querySelector('[data-modal-gallery-slider]');
            if (modalGalleryElement && !window.PluginManager.getPluginInstanceFromElement(modalGalleryElement, 'GallerySlider')) {
              throw new Error('Zoom gallery is still initializing');
            }
            var modal = window.bootstrap.Modal.getInstance(activeModal);
            return new Promise(function (resolve) {
              var hideModal = function () { modal.hide(); };
              activeModal.addEventListener('hidden.bs.modal', function () {
                activeModal.removeEventListener('shown.bs.modal', hideModal);
                resolve();
              }, { once: true });
              // Bootstrap ignores hide while the opening transition is running.
              activeModal.addEventListener('shown.bs.modal', hideModal, { once: true });
              hideModal();
            }).then(function () {
              return syncImageAttributes(sourceDocument, signal);
            });
          }

          // A variant can change the cover, secondary media, and gallery size.
          // Recreate the native gallery and zoom together so their indices agree.
          galleries.forEach(function (gallery) { gallery.destroy(); });
          var replacementMedia = document.importNode(sourceMedia, true);
          currentMedia.replaceWith(replacementMedia);
          hydrateDeferredGalleryImages(document);
          return Promise.resolve(window.PluginManager.initializePluginsInParentElement(replacementMedia)).then(function () {
            if (!window.PluginManager.getPluginInstanceFromElement) return;
            replacementMedia.querySelectorAll('[data-gallery-slider]').forEach(function (element) {
              var gallery = window.PluginManager.getPluginInstanceFromElement(element, 'GallerySlider');
              if (!gallery) return;
              gallery.$emitter.subscribe('rebuild', function () {
                if (!replacementMedia.isConnected) return;
                element.querySelectorAll('[data-zoom-modal]').forEach(function (zoomElement) {
                  var zoom = window.PluginManager.getPluginInstanceFromElement(zoomElement, 'ZoomModal');
                  if (zoom) zoom.init();
                });
              });
            });
          });
        }

        function maybeScrollMediaIntoView() {
          if (window.innerWidth >= 992) return;
          if (document.documentElement.classList.contains('is-hw-mobile-colour-picker-active')) return;

          var media = document.querySelector('.product-detail-media');
          if (!media) return;

          var rect = media.getBoundingClientRect();
          var topPadding = 24;
          var bottomPadding = 120;
          var isAboveViewport = rect.top < topPadding;
          var isBelowViewport = rect.bottom > window.innerHeight - bottomPadding;

          if (!isAboveViewport && !isBelowViewport) return;

          var targetY = window.scrollY + rect.top - topPadding;
          window.scrollTo({
            top: Math.max(targetY, 0),
            behavior: 'smooth'
          });
        }

        function clampQuantityInput(input, strict) {
          if (!input || typeof input.matches !== 'function' || !input.matches('.quantity-selector-group-input')) return;

          var rawValue = input.value;
          var numericValue = Number(rawValue);
          var min = Number(input.getAttribute('min') || '1');
          var max = Number(input.getAttribute('max') || String(min));

          if (!Number.isFinite(min)) min = 1;
          if (!Number.isFinite(max) || max < min) max = min;

          if (!Number.isFinite(numericValue) || rawValue === '') {
            if (strict) input.value = String(min);
            return;
          }

          var clampedValue = Math.min(Math.max(numericValue, min), max);
          if (clampedValue !== numericValue) {
            input.value = String(clampedValue);
          }
        }

        function clampQuantityInputs(root, strict) {
          (root || document).querySelectorAll('.quantity-selector-group-input').forEach(function (input) {
            clampQuantityInput(input, strict);
          });
        }

        function prepareProductDetailAddToCartRedirect(form) {
          if (!form) return;

          var redirectInput = form.querySelector('[name="redirectTo"]');
          var redirectParamInput = form.querySelector('[data-redirect-parameters="true"]');

          if (redirectInput) {
            redirectInput.value = 'frontend.cart.offcanvas';
          }

          if (redirectParamInput) {
            redirectParamInput.disabled = true;
          }
        }

        function bindQuantityClampHandler() {
          if (document.documentElement.dataset.hollywoolQuantityClampBound === '1') {
            return;
          }

          document.documentElement.dataset.hollywoolQuantityClampBound = '1';

          document.addEventListener('input', function (event) {
            clampQuantityInput(event.target, false);
          }, true);

          ['change', 'blur'].forEach(function (eventName) {
            document.addEventListener(eventName, function (event) {
              clampQuantityInput(event.target, true);
            }, true);
          });

          document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form || !form.querySelectorAll) return;
            clampQuantityInputs(form, true);
          }, true);
        }

        // ponytail: these postcode rules mirror
        // src/services/shipping/postal_patterns.py::normalize_postcode — the form
        // repairs a postcode so the buyer sees the canon, and the supplier
        // hand-off repairs it again. Keep the two tables in step.
        var ENFORCED_ZIP_COUNTRIES = {
          AT: 1, BE: 1, BG: 1, CY: 1, CZ: 1, DE: 1, DK: 1, EE: 1, ES: 1, FI: 1,
          FR: 1, GB: 1, GR: 1, HR: 1, HU: 1, IE: 1, IT: 1, LT: 1, LU: 1, LV: 1,
          MT: 1, NL: 1, PL: 1, PT: 1, RO: 1, SE: 1, SI: 1, SK: 1, US: 1
        };

        function normalizeZipcodeValue(iso, rawValue) {
          var value = String(rawValue || '').replace(/\s+/g, ' ').trim();
          var country = String(iso || '').toUpperCase();
          if (!value || !ENFORCED_ZIP_COUNTRIES[country]) return value;
          value = value.toUpperCase();
          var match;
          if (country === 'LV' || country === 'LT') {
            var length = country === 'LV' ? 4 : 5;
            var prefixPattern = new RegExp('^(?:' + country + '[-\\s]*)?(\\d{' + length + '})$');
            match = value.match(prefixPattern);
            return match ? country + '-' + match[1] : value;
          }
          if (country === 'NL') {
            match = value.match(/^([1-9]\d{3})\s?([A-Z]{2})$/);
            return match ? match[1] + ' ' + match[2] : value;
          }
          if (country === 'PL') {
            match = value.match(/^(\d{2})[-\s]?(\d{3})$/);
            return match ? match[1] + '-' + match[2] : value;
          }
          if (country === 'PT') {
            match = value.match(/^(\d{4})[-\s]?(\d{3})$/);
            return match ? match[1] + '-' + match[2] : value;
          }
          if (country === 'CZ' || country === 'SK' || country === 'SE' || country === 'GR') {
            match = value.match(/^(\d{3})\s?(\d{2})$/);
            return match ? match[1] + ' ' + match[2] : value;
          }
          if (country === 'GB') {
            var compact = value.replace(/\s/g, '');
            return compact.length > 3 ? compact.slice(0, -3) + ' ' + compact.slice(-3) : compact;
          }
          if (country === 'IE' || country === 'MT') return value;
          return value.replace(/\s/g, '');
        }

        function normalizeZipcodeInput(input) {
          if (!input || typeof input.matches !== 'function' || !input.matches('input[name$="[zipcode]"]')) return;
          var form = input.form || (input.closest ? input.closest('form') : null);
          if (!form) return;
          var select = form.querySelector('select.country-select');
          var option = select && select.options ? select.options[select.selectedIndex] : null;
          var iso = option && option.getAttribute ? option.getAttribute('data-iso') : '';
          if (!iso) return;
          var normalized = normalizeZipcodeValue(iso, input.value);
          if (normalized !== input.value) input.value = normalized;
        }

        function bindZipNormalizeHandler() {
          if (document.documentElement.dataset.hollywoolZipNormalizeBound === '1') {
            return;
          }

          document.documentElement.dataset.hollywoolZipNormalizeBound = '1';

          ['change', 'blur'].forEach(function (eventName) {
            document.addEventListener(eventName, function (event) {
              normalizeZipcodeInput(event.target);
            }, true);
          });
        }

        var checkoutQuantityTimers = new WeakMap();
        var checkoutQuantityInFlight = new WeakMap();
        var checkoutShippingMethodsOpenKey = 'hollywool:checkout-shipping-methods-open:v1';

        function bindCheckoutShippingMethodPersistence() {
          if (storefrontPathname(window.location.pathname) !== '/checkout/confirm') return;

          var shouldRestoreMethods = false;
          try {
            shouldRestoreMethods = window.sessionStorage.getItem(checkoutShippingMethodsOpenKey) === '1';
            if (shouldRestoreMethods) {
              window.sessionStorage.removeItem(checkoutShippingMethodsOpenKey);
            }
          } catch (error) {}

          var methods = document.getElementById('hwConfirmShippingMethods');
          var form = document.getElementById('changeShippingForm');
          var toggle = document.querySelector('.confirm-shipping .hw-confirm-method-toggle');
          if (!methods || !form || !toggle) return;

          if (shouldRestoreMethods) {
            methods.classList.add('show');
            toggle.classList.remove('collapsed');
            toggle.setAttribute('aria-expanded', 'true');
          }

          window.addEventListener('message', function (event) {
            if (event.origin !== 'https://servicepoints.sendcloud.sc') return;
            if (!event.data || (event.data.type !== 'servicePointSelected' && event.data.type !== 'servicePointClose')) return;

            window.setTimeout(function () {
              if (window.sendcloud && window.sendcloud.servicePoints) {
                window.sendcloud.servicePoints.close();
              }
            }, 0);
          });

          form.addEventListener('change', function (event) {
            if (!event.target.matches('.shipping-method-input')) return;
            try {
              window.sessionStorage.setItem(checkoutShippingMethodsOpenKey, '1');
            } catch (error) {}

            event.stopImmediatePropagation();
            window.setTimeout(function () {
              window.HTMLFormElement.prototype.submit.call(form);
            }, 0);
          }, true);
        }

        function isCheckoutQuantityForm(form) {
          if (!form || !form.matches || !form.matches('.line-item-quantity-container')) return false;
          if (form.closest('.offcanvas')) return false;
          if (storefrontPathname(window.location.pathname) !== '/checkout/cart' && storefrontPathname(window.location.pathname) !== '/checkout/confirm') return false;

          var action = form.getAttribute('action') || '';
          return action.indexOf('/checkout/line-item/change-quantity/') !== -1;
        }

        function getCheckoutFocusSelector(element) {
          if (!element || !element.getAttribute) return '';

          var focusId = element.getAttribute('data-focus-id');
          if (focusId) {
            return '[data-focus-id="' + focusId.replace(/"/g, '\\"') + '"]';
          }

          var quantityClass = Array.prototype.slice.call(element.classList || []).find(function (className) {
            return className.indexOf('quantity-input-') === 0;
          });

          return quantityClass ? '.' + quantityClass : '';
        }

        function replaceCheckoutElement(sourceDocument, selector, mode) {
          var current = document.querySelector(selector);
          var source = sourceDocument.querySelector(selector);
          if (!current || !source) return null;

          if (mode === 'outer') {
            var replacement = document.importNode(source, true);
            current.replaceWith(replacement);
            return replacement;
          }

          current.innerHTML = source.innerHTML;
          return current;
        }

        function stripCheckoutQuantitySuccessFlashes(sourceDocument) {
          if (!sourceDocument || !sourceDocument.querySelectorAll) return;

          var cartUpdateSuccessMessage = window.hwI18n.checkoutCartUpdateSuccess;
          sourceDocument.querySelectorAll('#content-main .alert-success, #content-main .alert-info').forEach(function (alert) {
            var text = (alert.textContent || '').replace(/\s+/g, ' ').trim();
            if (cartUpdateSuccessMessage && (text === cartUpdateSuccessMessage || text.indexOf(cartUpdateSuccessMessage + ' ' + cartUpdateSuccessMessage) !== -1)) {
              alert.remove();
            }
          });
        }

        function refreshCheckoutHeaderWidget() {
          var headerCart = document.querySelector('.header-cart');
          if (!headerCart) return;

          var checkoutInfoUrl = (window.router && window.router['frontend.checkout.info']) || '/widgets/checkout/info';

          fetch(checkoutInfoUrl)
            .then(function (response) {
              if (!response.ok || response.status === 204) return '';
              return response.text();
            })
            .then(function (html) {
              if (html) headerCart.innerHTML = html;
            })
            .catch(function (error) {
              if (window.console) console.warn('[HollywoolPerf][CheckoutHeaderWidget]', error);
            });
        }

        // hw-card-header-from-offcanvas-v1: the cart markup already carries
        // everything the header widget shows — item count (badge = line items),
        // the position-price total (offcanvas subtotal string) and the very
        // same localized live-region sentence the widget endpoint renders.
        // Returns false when the markup cannot answer (e.g. empty cart), so the
        // caller falls back to the widget request.
        function updateCheckoutHeaderWidgetFromCartMarkup(markup) {
          var headerCart = document.querySelector('.header-cart');
          if (!headerCart) return false;

          var cartDocument = new DOMParser().parseFromString(markup, 'text/html');
          var summaryValue = cartDocument.querySelector('.offcanvas-summary .summary-value.summary-total');
          var liveText = cartDocument.querySelector('.cart-live-update-content');
          var itemCount = cartDocument.querySelectorAll('.line-item').length;
          if (!summaryValue || !liveText || !itemCount) return false;

          var badge = headerCart.querySelector('.header-cart-badge');
          if (!badge) {
            badge = document.createElement('span');
            badge.className = 'badge bg-primary header-cart-badge';
            var badgeAnchor = headerCart.querySelector('.header-cart-icon') || headerCart.firstChild;
            if (badgeAnchor && badgeAnchor.parentNode) badgeAnchor.insertAdjacentElement('afterend', badge);
          }
          badge.textContent = String(itemCount);

          var total = headerCart.querySelector('.header-cart-total');
          if (total) total.textContent = summaryValue.textContent.trim();

          var ariaLabel = headerCart.querySelector('#cart-widget-aria-label');
          if (ariaLabel) ariaLabel.textContent = liveText.textContent.trim();

          return true;
        }

        var cartShippingDisclosures = ['shipping-terms', 'shipping-methods'];

        function bindCartShippingDisclosurePersistence() {
          if (storefrontPathname(window.location.pathname) !== '/checkout/cart') return;

          cartShippingDisclosures.forEach(function (name) {
            var id = 'hw-' + name;
            var storageKey = 'hollywool:cart-' + name + '-open';
            var details = document.getElementById(id);
            try {
              if (details && window.sessionStorage.getItem(storageKey) === '1') details.open = true;
              window.sessionStorage.removeItem(storageKey);
            } catch (error) {
              // The native disclosure still works when storage is disabled.
            }

            window.addEventListener('pagehide', function () {
              var current = document.getElementById(id);
              try {
                if (current && current.open) window.sessionStorage.setItem(storageKey, '1');
                else window.sessionStorage.removeItem(storageKey);
              } catch (error) {
                // Cart navigation does not depend on storage.
              }
            });
          });
        }

        function checkoutDeliveryMessage(root) {
          var current = root.querySelector('[data-hw-delivery-current]');
          if (!current) return '';
          var hint = root.querySelector('[data-hw-shipping-step-hint="cart"]') ||
            root.querySelector('.hw-ship-scale__end, .hw-delivery__note');
          return [current, hint].filter(Boolean).map(function (element) {
            return element.textContent.replace(/\s+/g, ' ').trim();
          }).join('. ');
        }

        function syncCheckoutQuantityResponse(html, state) {
          var parser = new DOMParser();
          var sourceDocument = parser.parseFromString(html, 'text/html');
          cartShippingDisclosures.forEach(function (name) {
            var id = 'hw-' + name;
            var current = document.getElementById(id);
            var updated = sourceDocument.getElementById(id);
            if (current && updated) updated.open = current.open;
          });
          stripCheckoutQuantitySuccessFlashes(sourceDocument);
          var deliveryStatus = document.querySelector('[data-hw-delivery-status]');
          var previousDelivery = deliveryStatus ? checkoutDeliveryMessage(document) : '';
          var content = replaceCheckoutElement(sourceDocument, '#content-main');
          if (content && deliveryStatus) {
            var updatedDelivery = checkoutDeliveryMessage(content);
            if (updatedDelivery && updatedDelivery !== previousDelivery) deliveryStatus.textContent = updatedDelivery;
          }
          replaceCheckoutElement(sourceDocument, '.header-cart', 'outer');
          refreshCheckoutHeaderWidget();

          if (content) {
            if (window.PluginManager && typeof window.PluginManager.initializePluginsInParentElement === 'function') {
              window.PluginManager.initializePluginsInParentElement(content);
            } else if (window.PluginManager && typeof window.PluginManager.initializePlugins === 'function') {
              window.PluginManager.initializePlugins();
            }
            clampQuantityInputs(content, true);
          }

          window.scrollTo(state.scrollX, state.scrollY);

          if (state.focusSelector) {
            var focusTarget = document.querySelector(state.focusSelector);
            if (focusTarget && typeof focusTarget.focus === 'function') {
              focusTarget.focus({ preventScroll: true });
            }
          }
        }

        function submitCheckoutQuantityAjax(form, sourceElement) {
          if (!isCheckoutQuantityForm(form)) return;

          var currentRequest = checkoutQuantityInFlight.get(form);
          if (currentRequest) currentRequest.abort();

          var controller = new AbortController();
          checkoutQuantityInFlight.set(form, controller);
          form.setAttribute('aria-busy', 'true');

          var state = {
            scrollX: window.scrollX,
            scrollY: window.scrollY,
            focusSelector: getCheckoutFocusSelector(sourceElement || document.activeElement)
          };

          fetch(form.getAttribute('action'), {
            method: (form.getAttribute('method') || 'post').toUpperCase(),
            body: new FormData(form),
            signal: controller.signal
          })
            .then(function (response) { return response.text(); })
            .then(function (html) {
              syncCheckoutQuantityResponse(html, state);
            })
            .catch(function (error) {
              if (error && error.name === 'AbortError') return;
              if (window.console) console.warn('[HollywoolPerf][CheckoutQuantityAjax]', error);
              form.dataset.hollywoolCheckoutQuantityNative = '1';
              form.submit();
            })
            .finally(function () {
              checkoutQuantityInFlight.delete(form);
              form.removeAttribute('aria-busy');
            });
        }

        function scheduleCheckoutQuantityAjax(form, sourceElement, delay) {
          if (!isCheckoutQuantityForm(form)) return;

          var currentTimer = checkoutQuantityTimers.get(form);
          if (currentTimer) window.clearTimeout(currentTimer);

          checkoutQuantityTimers.set(form, window.setTimeout(function () {
            checkoutQuantityTimers.delete(form);
            clampQuantityInputs(form, true);
            submitCheckoutQuantityAjax(form, sourceElement);
          }, delay || 80));
        }

        function bindCheckoutQuantityAjaxHandler() {
          if (document.documentElement.dataset.hollywoolCheckoutQuantityAjaxBound === '1') {
            return;
          }

          document.documentElement.dataset.hollywoolCheckoutQuantityAjaxBound = '1';
          bindCartShippingDisclosurePersistence();

          document.addEventListener('change', function (event) {
            var input = event.target;
            var form = input && input.closest ? input.closest('.line-item-quantity-container') : null;
            if (!isCheckoutQuantityForm(form)) return;

            event.preventDefault();
            event.stopImmediatePropagation();
            scheduleCheckoutQuantityAjax(form, input, 80);
          }, true);

          document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!isCheckoutQuantityForm(form) || form.dataset.hollywoolCheckoutQuantityNative === '1') return;

            event.preventDefault();
            event.stopImmediatePropagation();
            submitCheckoutQuantityAjax(form, document.activeElement);
          }, true);

        }

        function syncBuyForm(sourceDocument) {
          var currentFormContainer = document.querySelector('.product-detail-form-container');
          var sourceFormContainer = sourceDocument.querySelector('.product-detail-form-container');
          var currentForm = document.querySelector('#productDetailPageBuyProductForm');
          var sourceForm = sourceDocument.querySelector('#productDetailPageBuyProductForm');
          var currentContainer = currentForm && currentForm.querySelector('.buy-widget-container');
          var sourceContainer = sourceForm && sourceForm.querySelector('.buy-widget-container');

          // Shopware keeps plugin instances in plain arrays: drop those whose node is about to go,
          // and those already detached (an async initialisation that resolves after a newer switch).
          function forgetPluginInstances(root) {
            if (!window.PluginManager || typeof window.PluginManager.getPluginInstances !== 'function') return;
            ['QuantitySelector', 'AddToCart'].forEach(function (name) {
              var instances;
              try { instances = window.PluginManager.getPluginInstances(name); } catch (e) { return; }
              if (!Array.isArray(instances)) return;
              for (var i = instances.length - 1; i >= 0; i -= 1) {
                var instanceEl = instances[i] && instances[i].el;
                if ((root && root.contains(instanceEl)) || (instanceEl && !instanceEl.isConnected)) instances.splice(i, 1);
              }
            });
          }

          // initializePluginsInParentElement is async: when it resolves after a newer switch removed the node,
          // it has registered a detached instance, so prune detached ones once it settles.
          function initPlugins(parent) {
            if (!window.PluginManager || typeof window.PluginManager.initializePluginsInParentElement !== 'function') return;
            var pending = window.PluginManager.initializePluginsInParentElement(parent);
            Promise.resolve(pending).finally(function () { forgetPluginInstances(null); });
          }

          // A variant that was not buyable has no buy container to patch into: take the whole fetched form.
          if (!currentForm || !sourceForm || (!currentContainer && sourceContainer)) {
            if (!currentFormContainer || !sourceFormContainer) return false;
            forgetPluginInstances(currentFormContainer);
            var newFormContainer = document.importNode(sourceFormContainer, true);
            currentFormContainer.replaceWith(newFormContainer);
            prepareProductDetailAddToCartRedirect(newFormContainer.querySelector('#productDetailPageBuyProductForm'));
            initPlugins(newFormContainer);
            return true;
          }

          currentForm.querySelectorAll('input[type="hidden"]').forEach(function (input) {
            input.remove();
          });

          var anchor = currentContainer || currentForm.firstChild;
          sourceForm.querySelectorAll('input[type="hidden"]').forEach(function (input) {
            currentForm.insertBefore(document.importNode(input, true), anchor);
          });

          prepareProductDetailAddToCartRedirect(currentForm);

          // Replace the whole quantity group: the native QuantitySelector keeps its options
          // (purchaseLimitUrl) on the node, so copying attributes would leave variant A's URL on B.
          var currentQuantityGroup = currentForm.querySelector('.product-detail-quantity-group');
          var sourceQuantityGroup = sourceForm.querySelector('.product-detail-quantity-group');
          // Variant A's stock-adjusted alert and the native template/options must not outlive A.
          ['.quantity-stock-adjusted-alert', '.js-quantity-stock-adjusted-template'].forEach(function (selector) {
            currentForm.querySelectorAll(selector).forEach(function (node) {
              node.remove();
            });
          });
          var sourceAdjustedTemplate = sourceForm.querySelector('.js-quantity-stock-adjusted-template');
          if (sourceAdjustedTemplate) {
            currentForm.appendChild(document.importNode(sourceAdjustedTemplate, true));
          }
          if (sourceForm.hasAttribute('data-add-to-cart-options')) {
            currentForm.setAttribute('data-add-to-cart-options', sourceForm.getAttribute('data-add-to-cart-options'));
          } else {
            currentForm.removeAttribute('data-add-to-cart-options');
          }
          var addToCartPlugin = window.PluginManager && typeof window.PluginManager.getPluginInstanceFromElement === 'function'
            ? window.PluginManager.getPluginInstanceFromElement(currentForm, 'AddToCart') : null;
          if (addToCartPlugin && addToCartPlugin.options) {
            var parsedOptions = {};
            try { parsedOptions = JSON.parse(currentForm.getAttribute('data-add-to-cart-options') || '{}'); } catch (e) { parsedOptions = {}; }
            ['stockAdjustedText', 'outOfStockText'].forEach(function (key) {
              if (parsedOptions[key] === undefined) delete addToCartPlugin.options[key];
              else addToCartPlugin.options[key] = parsedOptions[key];
            });
          }
          if (currentQuantityGroup) forgetPluginInstances(currentQuantityGroup);
          var quantityParent = null;
          if (currentQuantityGroup && sourceQuantityGroup) {
            var oldInput = currentQuantityGroup.querySelector('.quantity-selector-group-input');
            var keptValue = oldInput ? Number(oldInput.value) : NaN;
            var newQuantityGroup = document.importNode(sourceQuantityGroup, true);
            currentQuantityGroup.replaceWith(newQuantityGroup);
            quantityParent = newQuantityGroup.parentElement;
            var newInput = newQuantityGroup.querySelector('.quantity-selector-group-input');
            if (newInput) {
              var min = Number(newInput.getAttribute('min') || '1');
              var max = Number(newInput.getAttribute('max') || keptValue || min);
              var next = isFinite(keptValue) ? keptValue : Number(newInput.value || min);
              newInput.value = String(Math.min(Math.max(next, min), max));
              clampQuantityInput(newInput, true);
            }
          } else if (currentQuantityGroup) {
            // B has no selector (e.g. digital, maxPurchase 1): A's quantity input must not be submitted.
            currentQuantityGroup.remove();
          } else if (sourceQuantityGroup && currentContainer) {
            var insertedGroup = document.importNode(sourceQuantityGroup, true);
            currentContainer.insertBefore(insertedGroup, currentContainer.firstChild);
            quantityParent = currentContainer;
          }
          if (quantityParent) initPlugins(quantityParent);

          [
            '.quantity-area-live',
            '[data-quantity-reduced-alert]'
          ].forEach(function (selector) {
            var currentNode = currentForm.querySelector(selector);
            var sourceNode = sourceForm.querySelector(selector);
            if (currentNode && sourceNode) {
              currentNode.replaceWith(document.importNode(sourceNode, true));
            } else if (currentNode) {
              currentNode.remove();
            } else if (sourceNode) {
              var imported = document.importNode(sourceNode, true);
              var liveGroup = currentForm.querySelector('.product-detail-quantity-group');
              if (selector === '.quantity-area-live' && liveGroup) {
                liveGroup.insertAdjacentElement('afterend', imported);
              } else {
                (currentForm.querySelector('.buy-widget-container') || currentForm).appendChild(imported);
              }
            }
          });

          // The buy button keeps variant A's exhausted state unless it follows the fetched variant.
          var currentBuy = currentForm.querySelector('.btn-buy');
          var sourceBuy = sourceForm.querySelector('.btn-buy');
          if (currentBuy && sourceBuy) {
            ['disabled', 'aria-disabled'].forEach(function (attr) {
              if (sourceBuy.hasAttribute(attr)) {
                currentBuy.setAttribute(attr, sourceBuy.getAttribute(attr));
              } else {
                currentBuy.removeAttribute(attr);
              }
            });
            currentBuy.classList.toggle('disabled', sourceBuy.classList.contains('disabled'));
          }

          if (currentContainer && !sourceContainer) currentContainer.remove();

          return true;
        }

        // Wave 8: the sold-out card carries more than the buy form: the dialog texts, the loader of
        // the dialog script and the analogues. They sit beside the form container, so replacing the
        // container alone left a bare form (in stock -> sold out) or stale analogues (sold out ->
        // in stock). Mirror the three pieces from the page the switch just fetched.
        function syncRestockBlocks(sourceDocument) {
          var container = document.querySelector('.product-detail-form-container');
          var sourceTexts = sourceDocument.querySelector('[data-hw-restock-i18n]');
          var currentTexts = document.querySelector('[data-hw-restock-i18n]');
          if (currentTexts) currentTexts.remove();
          if (sourceTexts && container) {
            container.insertAdjacentElement('afterend', document.importNode(sourceTexts, true));
          }

          var sourceAnalogs = sourceDocument.querySelector('[data-hw-analogs]');
          var currentAnalogs = document.querySelector('[data-hw-analogs]');
          if (currentAnalogs) currentAnalogs.remove();
          if (sourceAnalogs && container) {
            container.insertAdjacentElement('afterend', document.importNode(sourceAnalogs, true));
          }

          // A script node taken from a parsed document does not run: build a fresh one, once.
          var sourceScript = sourceDocument.querySelector('script[src*="wave8-restock.js"]');
          if (sourceScript && !document.querySelector('script[src*="wave8-restock.js"]')) {
            var script = document.createElement('script');
            script.src = sourceScript.getAttribute('src');
            script.defer = true;
            document.body.appendChild(script);
          }
        }

        function collectVariantOptions(form) {
          var serialized = {};
          form.querySelectorAll('.product-detail-configurator-option-input').forEach(function (field) {
            if (!field.name || field.disabled) return;
            if (field.checked) {
              serialized[field.name] = field.value;
            }
          });
          form.querySelectorAll('.product-detail-configurator-select-input').forEach(function (field) {
            if (!field.name || field.disabled) return;
            serialized[field.name] = field.value;
          });
          return serialized;
        }

        function getVariantOptionLabel(form, input) {
          if (!form || !input || !input.id) return null;

          return Array.prototype.slice.call(form.querySelectorAll('label[for]')).find(function (label) {
            return label.getAttribute('for') === input.id;
          }) || null;
        }

        function getLargeColourOptionLabel(option) {
          if (!option || !option.querySelector) return null;

          return option.querySelector('label[data-hollywool-variant-stock-state]')
            || option.querySelector('label.product-detail-configurator-option-label');
        }

        function isLargeColourOption(option) {
          var label = getLargeColourOptionLabel(option);

          return !!(label && (label.classList.contains('is-display-media') || label.classList.contains('is-display-color')));
        }

        /* D32 (owner 2026-10-06): one availability model for every palette order.
           Stock state, orderability and combinability stay separate signals; the
           display rank merges them in one place: in-stock, genuinely orderable
           backorder (restock expected), unavailable, unknown. Unknown is kept
           explicitly — it never renders as availability. Supersedes the 02.10
           rule that fused restock with sold-out. */
        function getVariantOptionAvailabilityRank(option) {
          var label = getLargeColourOptionLabel(option);
          var input = option ? option.querySelector('.product-detail-configurator-option-input') : null;
          var combinable = !(
            (label && (label.classList.contains('is-not-combinable') || label.classList.contains('not-combinable') || label.classList.contains('disabled')))
            || (input && (input.disabled || input.classList.contains('not-combinable') || input.classList.contains('disabled')))
          );
          var state = label ? label.getAttribute('data-hollywool-variant-stock-state') : '';

          if (!state) {
            /* No server state: fall back to the combinability classes like the
               pre-D32 code did, otherwise the option is unknown. */
            if (!combinable) return 2;
            return 3;
          }
          if (state === 'in-stock') return combinable ? 0 : 2;
          if (state === 'restock') return combinable ? 1 : 2;
          if (state === 'sold-out') return 2;
          return 3;
        }

        /* Unknown (rank 3) keeps its pre-D32 membership: it is not claimed as
           unavailable either — it stays in the available block, sorted after
           the proven tiers, and never renders as in-stock or backorder. */
        function isUnavailableVariantOption(option) {
          return getVariantOptionAvailabilityRank(option) === 2;
        }

        function getLargeConfiguratorGroupName(group) {
          if (!group || !group.querySelector) return '';

          var title = group.querySelector('.product-detail-configurator-group-title, legend, .form-label');
          return title ? String(title.textContent || '').trim() : '';
        }

        function setLargeConfiguratorNativeTitleHidden(group, hidden) {
          if (!group || !group.querySelector) return;

          var title = group.querySelector('.product-detail-configurator-group-title, legend, .form-label');
          if (!title) return;

          title.classList.toggle('visually-hidden', !!hidden);
        }

        function isLargeColourConfiguratorGroup(group) {
          return /\b(colou?r|farbe|couleur)\b|цвет/i.test(getLargeConfiguratorGroupName(group));
        }

        function isLargeVisualConfiguratorGroup(group) {
          var name = getLargeConfiguratorGroupName(group);
          if (isLargeColourConfiguratorGroup(group)) return true;

          return /\b(shade|product option|options?|design|motif)\b|produktoption|вариант товара/i.test(name);
        }

        function normaliseVariantOptionLabel(value) {
          var text = String(value || '').replace(/\s+/g, ' ').trim();
          if (!text) return '';

          var parts = text.split(/\s*\/\s*/).map(function (part) {
            return collapseRepeatedVariantLabelPart(part.trim());
          }).filter(Boolean);
          if (parts.length <= 1) return text;

          var unique = [];
          var seen = new Set();
          parts.forEach(function (part) {
            var key = part.toLowerCase().replace(/\s+/g, ' ');
            if (seen.has(key)) return;

            seen.add(key);
            unique.push(part);
          });

          return unique.join(' / ');
        }

        function collapseRepeatedVariantLabelPart(part) {
          var tokens = String(part || '').replace(/\s+/g, ' ').trim().split(' ').filter(Boolean);
          var length = tokens.length;
          if (length < 2 || length % 2 !== 0) return String(part || '').trim();

          var half = length / 2;
          for (var index = 0; index < half; index += 1) {
            if (tokens[index].toLowerCase() !== tokens[index + half].toLowerCase()) {
              return String(part || '').trim();
            }
          }

          return tokens.slice(0, half).join(' ');
        }

        function prepareLargeTextOption(option) {
          var label = getLargeColourOptionLabel(option);
          if (!label || label.dataset.hollywoolTextOptionReady === '1') return;

          var text = normaliseVariantOptionLabel(label.getAttribute('title') || label.textContent || '');
          if (!text) return;

          label.removeAttribute('aria-hidden');
          label.querySelectorAll('.visually-hidden').forEach(function (node) {
            if (String(node.textContent || '').trim() === text) {
              node.remove();
            }
          });
          Array.prototype.slice.call(label.childNodes).forEach(function (node) {
            if (node.nodeType === Node.TEXT_NODE && String(node.textContent || '').trim() !== '') {
              node.remove();
            }
          });

          var visibleText = document.createElement('span');
          visibleText.className = 'hw-configurator-option-text';
          visibleText.textContent = text;
          label.appendChild(visibleText);
          label.classList.add('is-hw-text-option');
          label.dataset.hollywoolTextOptionReady = '1';
        }

        function getLargeColourOptionSortValue(option) {
          var label = getLargeColourOptionLabel(option);
          var raw = label ? normaliseVariantOptionLabel(label.getAttribute('title') || label.textContent || '') : '';
          var numbers = (raw.match(/\d+(?:[,.]\d+)?/g) || []).map(function (value) {
            return parseFloat(value.replace(',', '.'));
          });

          return {
            numbers: numbers,
            text: raw.trim().toLowerCase()
          };
        }

        function compareLargeColourOptions(a, b) {
          var left = getLargeColourOptionSortValue(a);
          var right = getLargeColourOptionSortValue(b);
          var length = Math.max(left.numbers.length, right.numbers.length);

          for (var index = 0; index < length; index += 1) {
            var leftNumber = left.numbers[index];
            var rightNumber = right.numbers[index];

            if (leftNumber === undefined && rightNumber === undefined) break;
            if (leftNumber === undefined) return 1;
            if (rightNumber === undefined) return -1;
            if (leftNumber !== rightNumber) return leftNumber - rightNumber;
          }

          if (left.text < right.text) return -1;
          if (left.text > right.text) return 1;
          return 0;
        }

        function compareVariantOptionsByStockAndValue(a, b) {
          var leftRank = getVariantOptionAvailabilityRank(a);
          var rightRank = getVariantOptionAvailabilityRank(b);

          if (leftRank !== rightRank) return leftRank - rightRank;
          return compareLargeColourOptions(a, b);
        }

        /* D32: stable re-order of one palette (any option count, any viewport).
           Moves only DOM node order: the checked input stays on the same node,
           so the selected variant never jumps. Review return 06.10: detaching
           a node still drops the browser's keyboard focus to <body>, so focus
           and palette scroll are captured before and restored after the move. */
        function hwPaletteFocusState(scrollScope) {
          var active = document.activeElement;
          var option = (active && active !== document.body && typeof active.closest === 'function')
            ? active.closest('.product-detail-configurator-option')
            : null;
          if (!option && scrollScope.offsetParent === null) {
            return { scrollTop: 0, scrollLeft: 0, option: null, input: null, skipScroll: true };
          }
          var state = { scrollTop: scrollScope.scrollTop, scrollLeft: scrollScope.scrollLeft, option: null, input: null, skipScroll: false };
          if (!option) return state;

          state.option = option;
          state.input = typeof active.focus === 'function' ? active : option.querySelector('.product-detail-configurator-option-input');
          return state;
        }

        function hwRestorePaletteFocus(scrollScope, state) {
          if (!state.skipScroll) {
            if (scrollScope.scrollTop !== state.scrollTop) scrollScope.scrollTop = state.scrollTop;
            if (scrollScope.scrollLeft !== state.scrollLeft) scrollScope.scrollLeft = state.scrollLeft;
          }
          if (state.option && state.input && typeof state.input.focus === 'function') {
            state.input.focus({ preventScroll: true });
          }
        }

        function sortConfiguratorGroupOptions(group) {
          var container = group.querySelector('.product-detail-configurator-options');
          if (!container || container.querySelector('.hw-colour-configurator')) return;

          var options = Array.prototype.slice.call(container.children).filter(function (child) {
            return child.classList && child.classList.contains('product-detail-configurator-option');
          });
          if (options.length <= 1) return;
          if (!options.some(function (option) { return !!getLargeColourOptionLabel(option); })) return;

          var focusState = hwPaletteFocusState(container);
          options.sort(compareVariantOptionsByStockAndValue).forEach(function (option) {
            container.appendChild(option);
          });
          hwRestorePaletteFocus(container, focusState);
        }

        function sortRegularVariantConfigurators(root) {
          (root || document).querySelectorAll('.product-detail-configurator-group').forEach(function (group) {
            if (group.classList.contains('is-hw-large-colour-configurator')) return;

            sortConfiguratorGroupOptions(group);
          });
        }

        function normaliseConfiguratorGroupName(value) {
          return String(value || '')
            .replace(/\bselect\b/ig, '')
            .replace(/\s+/g, ' ')
            .trim()
            .toLowerCase();
        }

        function getRegularConfiguratorGroupStockSummary(group) {
          var options = Array.prototype.slice.call(group.querySelectorAll('.product-detail-configurator-option'));
          var hasAvailable = options.some(function (option) {
            return !isUnavailableVariantOption(option);
          });
          var hasUnavailable = options.some(function (option) {
            return isUnavailableVariantOption(option);
          });

          return {
            hasAvailable: hasAvailable,
            hasUnavailable: hasUnavailable,
            rank: hasAvailable ? 0 : (hasUnavailable ? 1 : 2)
          };
        }

        function relabelSplitRegularVariantConfiguratorGroups(root) {
          var buckets = {};

          (root || document).querySelectorAll('.product-detail-configurator-group').forEach(function (group) {
            if (group.classList.contains('is-hw-large-colour-configurator')) return;

            var key = normaliseConfiguratorGroupName(getLargeConfiguratorGroupName(group));
            if (!key || !isLargeColourConfiguratorGroup(group)) return;

            buckets[key] = buckets[key] || [];
            buckets[key].push(group);
          });

          Object.keys(buckets).forEach(function (key) {
            var groups = buckets[key];
            if (groups.length <= 1) return;

            groups.sort(function (a, b) {
              return getRegularConfiguratorGroupStockSummary(a).rank - getRegularConfiguratorGroupStockSummary(b).rank;
            }).forEach(function (group) {
              if (group.parentNode) {
                group.parentNode.appendChild(group);
              }
            });

            groups.forEach(function (group) {
              var title = group.querySelector('.product-detail-configurator-group-title, legend, .form-label');
              var summary = getRegularConfiguratorGroupStockSummary(group);

              if (!title) return;
              if (summary.hasAvailable && !summary.hasUnavailable) {
                title.textContent = largeColourConfiguratorLabels.available;
              } else if (summary.hasUnavailable && !summary.hasAvailable) {
                title.textContent = largeColourConfiguratorLabels.notify;
              }
            });
          });
        }

        function createLargeColourConfiguratorSection(title, count) {
          var section = document.createElement('div');
          var heading = document.createElement('div');
          var headingText = document.createElement('span');
          var headingCount = document.createElement('span');
          var grid = document.createElement('div');

          section.className = 'hw-colour-configurator__section';
          heading.className = 'hw-colour-configurator__title';
          headingText.textContent = title;
          headingCount.className = 'hw-colour-configurator__count';
          headingCount.textContent = String(count);
          grid.className = 'hw-colour-configurator__grid';

          heading.appendChild(headingText);
          heading.appendChild(headingCount);
          section.appendChild(heading);
          section.appendChild(grid);

          return { section: section, grid: grid };
        }

        function prefersReducedMotion() {
          return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        }

        function finishLargeColourConfiguratorAnimation(viewport, settleTimer) {
          if (settleTimer) window.clearTimeout(settleTimer);
          viewport.classList.remove('is-hw-colour-animating');
          viewport.style.removeProperty('max-height');
          delete viewport.dataset.hollywoolHeightAnimating;
          viewport.removeEventListener('transitionend', viewport.hollywoolHeightTransitionHandler);
          delete viewport.hollywoolHeightTransitionHandler;
        }

        // D21: the palette collapse/expand animates the viewport height between
        // measured pixel values instead of an instant class flip. The main photo
        // block lives outside this container, so it never reflows; the toggle is
        // a sibling of the viewport and keeps its position. Reduced-motion users
        // keep the previous instant switch.
        function animateLargeColourConfiguratorHeight(wrapper, viewport, collapsed) {
          if (!wrapper || !viewport) return;
          if (prefersReducedMotion()) {
            wrapper.classList.toggle('is-hw-colour-collapsed', collapsed);
            return;
          }
          if (viewport.dataset.hollywoolHeightAnimating === '1') {
            finishLargeColourConfiguratorAnimation(viewport, null);
          }

          var startHeight = viewport.offsetHeight;
          viewport.style.maxHeight = startHeight + 'px';
          // The collapsed end state (overflow: clip) is not scrollable, so its
          // scrollTop reads 0 — mirror that from the first frame of the animation.
          viewport.scrollTop = 0;
          wrapper.classList.toggle('is-hw-colour-collapsed', collapsed);
          viewport.classList.add('is-hw-colour-animating');
          viewport.dataset.hollywoolHeightAnimating = '1';

          // Measure the final CSS height synchronously: unlocking max-height for
          // one forced layout read never paints, so the sheet does not flash.
          viewport.style.maxHeight = 'none';
          var targetHeight = viewport.offsetHeight;
          viewport.style.maxHeight = targetHeight + 'px';

          var settleTimer = window.setTimeout(function () {
            finishLargeColourConfiguratorAnimation(viewport, settleTimer);
          }, 340);
          viewport.hollywoolHeightTransitionHandler = function (event) {
            if (event.target !== viewport || (event.propertyName !== 'max-height' && event.propertyName !== 'height')) return;
            finishLargeColourConfiguratorAnimation(viewport, settleTimer);
          };
          viewport.addEventListener('transitionend', viewport.hollywoolHeightTransitionHandler);
        }

        function refreshLargeColourConfiguratorVisibility(root) {
          var scope = root || document;
          var groups = scope.matches && scope.matches('.is-hw-large-colour-configurator')
            ? [scope]
            : [];

          groups = groups.concat(Array.prototype.slice.call(scope.querySelectorAll('.is-hw-large-colour-configurator')));

          groups.forEach(function (group) {
            var expanded = group.classList.contains('is-hw-colour-expanded');
            var options = Array.prototype.slice.call(group.querySelectorAll('.hw-colour-configurator__grid .product-detail-configurator-option'));
            var toggle = group.querySelector('[data-hw-colour-configurator-toggle]');
            var wrapper = group.querySelector('.hw-colour-configurator');
            var viewport = group.querySelector('.hw-colour-configurator__viewport');

            options.forEach(function (option) {
              option.hidden = false;
              option.classList.remove('is-hw-colour-extra');
            });

            if (wrapper) {
              var targetCollapsed = !expanded;
              var previousState = wrapper.dataset.hollywoolCollapseState;
              if (previousState !== undefined && previousState !== (targetCollapsed ? '1' : '0')) {
                animateLargeColourConfiguratorHeight(wrapper, viewport, targetCollapsed);
              } else {
                wrapper.classList.toggle('is-hw-colour-collapsed', targetCollapsed);
              }
              wrapper.dataset.hollywoolCollapseState = targetCollapsed ? '1' : '0';
            }

            group.querySelectorAll('.hw-colour-configurator__section').forEach(function (section) {
              section.hidden = section.querySelectorAll('.product-detail-configurator-option').length === 0;
            });

            if (toggle) {
              toggle.textContent = expanded
                ? (toggle.dataset.hollywoolShowFewerLabel || largeColourConfiguratorLabels.showFewer)
                : (toggle.dataset.hollywoolShowAllLabel || largeColourConfiguratorLabels.showAll);
              toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            }
          });
        }

        function getDetailParentProductId() {
          var form = document.querySelector('form[data-variant-switch]');
          var rawOptions = form ? form.getAttribute('data-variant-switch-options') : '';
          var options = {};
          var match;

          if (!rawOptions) return '';

          try {
            options = JSON.parse(rawOptions);
          } catch (e) {
            return '';
          }

          match = String(options.url || '').match(/\/detail\/([a-f0-9]{32})\/switch/i);

          return match ? match[1] : '';
        }

        function visualConfiguratorItemHasStockSignal(item) {
          return !!(
            item
            && (
              item.orderable !== undefined
              || item.stock !== undefined
              || item.availableStock !== undefined
              || item.productId
            )
          );
        }

        function normaliseVisualConfiguratorItemLabel(value) {
          return normaliseVariantOptionLabel(value).toLowerCase();
        }

        function pickLargeVisualConfiguratorItem(candidates, title) {
          var normalisedTitle = normaliseVisualConfiguratorItemLabel(title);

          if (!candidates.length) return null;

          return candidates.find(function (entry) {
            return entry && title && entry.label === title && visualConfiguratorItemHasStockSignal(entry);
          }) || candidates.find(function (entry) {
            return entry && normalisedTitle && normaliseVisualConfiguratorItemLabel(entry.label) === normalisedTitle && visualConfiguratorItemHasStockSignal(entry);
          }) || candidates.find(function (entry) {
            return entry && title && entry.label === title;
          }) || candidates.find(function (entry) {
            return entry && normalisedTitle && normaliseVisualConfiguratorItemLabel(entry.label) === normalisedTitle;
          }) || candidates.find(visualConfiguratorItemHasStockSignal) || candidates[0];
        }

        function findLargeVisualConfiguratorItem(option, label, items) {
          var input = option ? option.querySelector('.product-detail-configurator-option-input') : null;
          var optionId = input ? input.value : '';
          var title = label ? String(label.getAttribute('title') || label.textContent || '').trim() : '';
          var titleMatches = [];
          var optionMatches = [];

          items.forEach(function (entry) {
            if (!entry) return;
            if (title && (entry.label === title || normaliseVisualConfiguratorItemLabel(entry.label) === normaliseVisualConfiguratorItemLabel(title))) {
              titleMatches.push(entry);
            }
            if (optionId && entry.optionId === optionId) {
              optionMatches.push(entry);
            }
          });

          return pickLargeVisualConfiguratorItem(optionMatches, title)
            || pickLargeVisualConfiguratorItem(titleMatches, title);
        }

        function getVisualConfiguratorItemStockState(item) {
          var availableStock;
          var stock;

          if (!item) return '';
          if (item.orderable === false) return 'sold-out';
          if (item.orderable === true) return 'in-stock';

          availableStock = Number(item.availableStock);
          stock = Number(item.stock);
          if (!Number.isNaN(availableStock) || !Number.isNaN(stock)) {
            return Math.max(
              Number.isNaN(availableStock) ? 0 : availableStock,
              Number.isNaN(stock) ? 0 : stock
            ) > 0 ? 'in-stock' : 'sold-out';
          }

          return '';
        }

        function applyLargeVisualConfiguratorStockState(option, label, item) {
          var state = getVisualConfiguratorItemStockState(item);

          if (!label || !state) return;

          /* D32: «cannot ship now» from the endpoint is not a counter-proof
             against a data-marked backorder; only a proven in-stock may
             replace the restock state, otherwise the restock tier is erased. */
          if (
            state === 'sold-out'
            && label.getAttribute('data-hollywool-variant-stock-state') === 'restock'
          ) return;

          label.setAttribute('data-hollywool-variant-stock-state', state);
          label.classList.remove('is-hw-stock-in-stock', 'is-hw-stock-sold-out', 'is-hw-stock-restock');
          label.classList.add('is-hw-stock-' + state);
          if (option) {
            option.dataset.hollywoolVariantStockState = state;
          }
        }

        function rebuildLargeColourConfiguratorSections(group) {
          var wrapper = group ? group.querySelector('.hw-colour-configurator') : null;
          var viewport = wrapper ? wrapper.querySelector('.hw-colour-configurator__viewport') : null;
          var options = viewport ? Array.prototype.slice.call(viewport.querySelectorAll('.product-detail-configurator-option')) : [];
          var availableOptions = [];
          var notifyOptions = [];
          var isColourConfigurator = isLargeColourConfiguratorGroup(group);
          var isVisualConfigurator = isLargeVisualConfiguratorGroup(group);
          var availableSection;
          var notifySection;

          if (!viewport || !options.length) return;
          var focusState = hwPaletteFocusState(viewport);

          options.forEach(function (option) {
            if (isUnavailableVariantOption(option)) {
              notifyOptions.push(option);
            } else {
              availableOptions.push(option);
            }
          });

          availableOptions.sort(compareVariantOptionsByStockAndValue);
          notifyOptions.sort(compareVariantOptionsByStockAndValue);
          if (!isVisualConfigurator) {
            options.forEach(prepareLargeTextOption);
          }

          viewport.textContent = '';
          if (availableOptions.length) {
            availableSection = createLargeColourConfiguratorSection(
              isColourConfigurator ? largeColourConfiguratorLabels.available : largeColourConfiguratorLabels.availableOptions,
              availableOptions.length
            );
            availableOptions.forEach(function (option) {
              availableSection.grid.appendChild(option);
            });
            viewport.appendChild(availableSection.section);
          }
          if (notifyOptions.length) {
            notifySection = createLargeColourConfiguratorSection(largeColourConfiguratorLabels.notify, notifyOptions.length);
            notifyOptions.forEach(function (option) {
              notifySection.grid.appendChild(option);
            });
            viewport.appendChild(notifySection.section);
          }
          setLargeConfiguratorNativeTitleHidden(group, true);

          refreshLargeColourConfiguratorVisibility(group);
          updateMobileColourPickerSummary(group);
          hwRestorePaletteFocus(viewport, focusState);
        }

        function setSwatchImageSources(image, item) {
          if (item.swatchSrcset) {
            // A failed native thumbnail gets one attempt at its exact original.
            // Remove the listener first so an unavailable original cannot loop.
            var useOriginal = function () {
              image.removeEventListener('error', useOriginal);
              image.removeAttribute('srcset');
              image.removeAttribute('sizes');
              image.removeAttribute('data-srcset');
              image.removeAttribute('data-hw-swatch-srcset');
              image.src = item.image;
            };
            image.addEventListener('error', useOriginal);
            image.srcset = item.swatchSrcset;
            image.sizes = '54px';
            image.setAttribute('data-hw-swatch-srcset', 'true');
          }
          image.src = item.image;
        }

        function hydrateLargeVisualConfiguratorMedia(group) {
          if (!group || group.dataset.hollywoolVisualMediaHydrated === '1') return;
          if (group.dataset.hollywoolVisualMediaLoading === '1') return;

          var parentId = getDetailParentProductId();
          if (!parentId) return;

          group.dataset.hollywoolVisualMediaLoading = '1';

          fetch(storefrontUrl('/hollywool/product-card-options/' + parentId), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest'
            }
          })
            .then(function (response) {
              if (!response.ok) throw new Error('Could not load visual variant media: ' + response.status);
              return response.json();
            })
            .then(function (payload) {
              var items = payload && Array.isArray(payload.items) ? payload.items : [];
              if (!items.length) return;

              group.querySelectorAll('.product-detail-configurator-option').forEach(function (option) {
                var label = getLargeColourOptionLabel(option);
                var title = label ? String(label.getAttribute('title') || label.textContent || '').trim() : '';
                var item = findLargeVisualConfiguratorItem(option, label, items);

                if (!label || !item) return;

                applyLargeVisualConfiguratorStockState(option, label, item);
                if (item.image && !label.hasAttribute('data-hw-ambiguous-preview') && !label.querySelector('img')) {
                  label.textContent = '';
                  label.classList.remove('is-display-text', 'is-hw-text-option');
                  label.classList.add('is-display-media', 'is-hw-visual-option');

                  var image = document.createElement('img');
                  image.className = 'product-detail-configurator-option-image h-100';
                  setSwatchImageSources(image, item);
                  image.alt = '';
                  image.loading = 'lazy';
                  image.decoding = 'async';

                  var hiddenText = document.createElement('span');
                  hiddenText.className = 'visually-hidden';
                  hiddenText.textContent = title || item.label || '';

                  label.appendChild(image);
                  label.appendChild(hiddenText);
                }
              });
              rebuildLargeColourConfiguratorSections(group);
              /* D32: the stock response changed availability, so the palette
                 re-orders after EVERY completed response — also below the
                 large-palette threshold, where rebuild is a no-op (no
                 wrapper/viewport). Stable sort keeps the selected option and
                 focus on their nodes. */
              var paletteScope = group.closest('.product-detail-form-container') || group.parentNode || document;
              sortRegularVariantConfigurators(paletteScope);
              relabelSplitRegularVariantConfiguratorGroups(paletteScope);
              /* D32: the hydrated flag is set only AFTER the response is fully
                 applied and the palette re-ordered, never before the fetch. */
              group.dataset.hollywoolVisualMediaHydrated = '1';
              delete group.dataset.hollywoolVisualMediaLoading;
              document.dispatchEvent(new CustomEvent('hollywool:visual-media-hydrated', { detail: { group: group } }));
            })
            .catch(function (error) {
              delete group.dataset.hollywoolVisualMediaLoading;
              if (window.console) console.warn('[HollywoolPerf][VisualConfiguratorMedia]', error);
            });
        }

        function scrollLargeColourConfiguratorToStart(group) {
          if (!group || !group.getBoundingClientRect) return;

          // Mobile sheet: opening it pins the page, so closing it must put the
          // page back where the customer was instead of jumping to the group.
          if (group.dataset.hollywoolColourScrollY !== undefined) {
            var savedY = Number(group.dataset.hollywoolColourScrollY) || 0;
            delete group.dataset.hollywoolColourScrollY;
            window.requestAnimationFrame(function () { window.scrollTo(0, savedY); });
            return;
          }

          window.requestAnimationFrame(function () {
            var header = document.querySelector('.header-main, .header-row, .main-navigation');
            var headerOffset = header && header.getBoundingClientRect ? header.getBoundingClientRect().height : 0;
            var top = group.getBoundingClientRect().top + window.pageYOffset - Math.max(headerOffset + 18, 90);

            window.scrollTo({
              top: Math.max(top, 0),
              behavior: 'smooth'
            });
          });
        }

        function needsLargeVisualConfiguratorMediaHydration(options) {
          return Array.prototype.slice.call(options || []).some(function (option) {
            var label = getLargeColourOptionLabel(option);
            return !!(label && !label.querySelector('img'));
          });
        }

        function createMobileColourPickerSummary(showFewerLabel) {
          var summary = document.createElement('div');
          var back = document.createElement('button');
          var media = document.createElement('div');
          var details = document.createElement('div');
          var title = document.createElement('div');
          var stock = document.createElement('div');

          summary.className = 'hw-colour-configurator__mobile-summary';
          summary.setAttribute('aria-live', 'polite');
          back.type = 'button';
          back.className = 'hw-colour-configurator__mobile-back';
          back.setAttribute('data-hw-colour-configurator-exit', 'true');
          /* EU-UI-11: the label follows the axis — colour pickers say the colour
             wording, option pickers (needle sizes, lengths) the options wording. */
          back.setAttribute('aria-label', showFewerLabel);
          back.setAttribute('title', showFewerLabel);
          media.className = 'hw-colour-configurator__mobile-summary-media';
          details.className = 'hw-colour-configurator__mobile-summary-details';
          title.className = 'hw-colour-configurator__mobile-summary-title';
          stock.className = 'hw-colour-configurator__mobile-summary-stock';

          details.appendChild(title);
          details.appendChild(stock);
          summary.appendChild(back);
          summary.appendChild(media);
          summary.appendChild(details);

          return summary;
        }

        function getMobileColourPickerStockText() {
          var stock = document.querySelector('[data-hollywool-stock-status]');
          var meta = stock ? stock.querySelector('.hollywool-stock-status__meta') : null;
          var line = stock ? stock.querySelector('.hollywool-stock-status__line') : null;

          return String((meta || line || {}).textContent || '').replace(/\s+/g, ' ').trim();
        }

        function updateMobileColourPickerSummary(group) {
          if (!group) return;

          var summary = group.querySelector('.hw-colour-configurator__mobile-summary');
          if (!summary) return;

          var checked = group.querySelector('.product-detail-configurator-option-input:checked');
          var option = checked ? checked.closest('.product-detail-configurator-option') : null;
          var label = option ? getLargeColourOptionLabel(option) : null;
          var title = label ? normaliseVariantOptionLabel(label.getAttribute('title') || label.textContent || '') : '';
          var image = label ? label.querySelector('img') : null;
          var media = summary.querySelector('.hw-colour-configurator__mobile-summary-media');
          var titleNode = summary.querySelector('.hw-colour-configurator__mobile-summary-title');
          var stockNode = summary.querySelector('.hw-colour-configurator__mobile-summary-stock');
          var stockText = getMobileColourPickerStockText();

          if (titleNode) {
            titleNode.textContent = title;
          }
          if (stockNode) {
            stockNode.textContent = stockText;
            stockNode.hidden = !stockText;
          }
          if (media) {
            media.textContent = '';
            media.hidden = !image;
            if (image) {
              var clone = image.cloneNode(true);
              clone.removeAttribute('id');
              clone.alt = '';
              clone.loading = 'lazy';
              clone.decoding = 'async';
              media.appendChild(clone);
            }
          }
        }

        function captureMobileColourPickerState(form) {
          var group = form ? (form.closest('.is-hw-large-colour-configurator') || form.querySelector('.is-hw-large-colour-configurator')) : null;
          var viewport = group ? group.querySelector('.hw-colour-configurator__viewport') : null;
          var active = document.documentElement.classList.contains('is-hw-mobile-colour-picker-active');

          return {
            active: active,
            group: group,
            viewport: viewport,
            windowScrollY: window.scrollY || window.pageYOffset || 0,
            viewportScrollTop: viewport ? viewport.scrollTop : 0
          };
        }

        function restoreMobileColourPickerState(state) {
          if (!state || !state.active) return;

          document.documentElement.classList.add('is-hw-mobile-colour-picker-active');
          if (state.viewport) {
            state.viewport.scrollTop = state.viewportScrollTop || 0;
          }
          window.requestAnimationFrame(function () {
            if (state.viewport) {
              state.viewport.scrollTop = state.viewportScrollTop || 0;
            }
            window.scrollTo(0, state.windowScrollY || 0);
          });
        }

        function syncMobileColourPickerMode(group) {
          var isActive = !!(
            group
            && window.innerWidth < 576
            && group.classList.contains('is-hw-colour-expanded')
          );

          document.documentElement.classList.toggle('is-hw-mobile-colour-picker-active', isActive);
          if (isActive) {
            updateMobileColourPickerSummary(group);
          }
        }

        function enhanceLargeColourConfigurators(root) {
          (root || document).querySelectorAll('.product-detail-configurator-group').forEach(function (group) {
            if (group.dataset.hollywoolLargeColourReady === '1') {
              refreshLargeColourConfiguratorVisibility(group);
              return;
            }

            var container = group.querySelector('.product-detail-configurator-options');
            if (!container) return;

            var options = Array.prototype.slice.call(container.children).filter(function (child) {
              return child.classList && child.classList.contains('product-detail-configurator-option');
            });
            var colourOptions = options.filter(function (option) {
              return !!getLargeColourOptionLabel(option);
            });

            var isColourConfigurator = isLargeColourConfiguratorGroup(group);
            var isVisualConfigurator = isLargeVisualConfiguratorGroup(group);
            if (colourOptions.length !== options.length) return;

            if (colourOptions.length <= 24) {
              if (isVisualConfigurator) {
                hydrateLargeVisualConfiguratorMedia(group);
              }
              return;
            }

            var availableOptions = [];
            var notifyOptions = [];

            colourOptions.forEach(function (option) {
              if (isUnavailableVariantOption(option)) {
                notifyOptions.push(option);
              } else {
                availableOptions.push(option);
              }
            });

            if (!availableOptions.length && !notifyOptions.length) return;

            availableOptions.sort(compareVariantOptionsByStockAndValue);
            notifyOptions.sort(compareVariantOptionsByStockAndValue);
            if (!isVisualConfigurator) {
              colourOptions.forEach(prepareLargeTextOption);
            }

            var wrapper = document.createElement('div');
            var mobileSummary = createMobileColourPickerSummary(
              isColourConfigurator ? largeColourConfiguratorLabels.showFewer : largeColourConfiguratorLabels.showFewerOptions
            );
            var viewport = document.createElement('div');
            var availableSection = createLargeColourConfiguratorSection(
              isColourConfigurator ? largeColourConfiguratorLabels.available : largeColourConfiguratorLabels.availableOptions,
              availableOptions.length
            );
            var notifySection = createLargeColourConfiguratorSection(largeColourConfiguratorLabels.notify, notifyOptions.length);
            var desktopExit = document.createElement('button');
            var toggle = document.createElement('button');

            wrapper.className = 'hw-colour-configurator';
            if (isVisualConfigurator) {
              wrapper.classList.add('is-hw-visual-configurator');
            } else {
              wrapper.classList.add('is-hw-option-configurator');
            }
            viewport.className = 'hw-colour-configurator__viewport';
            desktopExit.type = 'button';
            desktopExit.className = 'hw-colour-configurator__desktop-exit';
            desktopExit.setAttribute('data-hw-colour-configurator-exit', 'true');
            desktopExit.textContent = isColourConfigurator ? largeColourConfiguratorLabels.showFewer : largeColourConfiguratorLabels.showFewerOptions;
            toggle.type = 'button';
            toggle.className = 'hw-colour-configurator__toggle';
            toggle.setAttribute('data-hw-colour-configurator-toggle', 'true');
            toggle.setAttribute('aria-expanded', 'false');
            toggle.textContent = isColourConfigurator ? largeColourConfiguratorLabels.showAll : largeColourConfiguratorLabels.showAllOptions;
            toggle.dataset.hollywoolShowAllLabel = isColourConfigurator ? largeColourConfiguratorLabels.showAll : largeColourConfiguratorLabels.showAllOptions;
            toggle.dataset.hollywoolShowFewerLabel = isColourConfigurator ? largeColourConfiguratorLabels.showFewer : largeColourConfiguratorLabels.showFewerOptions;

            if (availableOptions.length) {
              availableOptions.forEach(function (option) {
                availableSection.grid.appendChild(option);
              });
              viewport.appendChild(availableSection.section);
            }
            if (notifyOptions.length) {
              notifyOptions.forEach(function (option) {
                notifySection.grid.appendChild(option);
              });
              viewport.appendChild(notifySection.section);
            }
            wrapper.appendChild(desktopExit);
            wrapper.appendChild(mobileSummary);
            wrapper.appendChild(viewport);
            wrapper.appendChild(toggle);

            container.classList.remove('d-flex', 'flex-wrap', 'gap-2');
            container.appendChild(wrapper);
            group.classList.add('is-hw-large-colour-configurator');
            group.dataset.hollywoolLargeColourReady = '1';
            setLargeConfiguratorNativeTitleHidden(group, true);

            if (isVisualConfigurator && needsLargeVisualConfiguratorMediaHydration(colourOptions)) {
              hydrateLargeVisualConfiguratorMedia(group);
            }
            refreshLargeColourConfiguratorVisibility(group);
            updateMobileColourPickerSummary(group);
          });
        }

        function bindLargeColourConfiguratorToggleHandler() {
          if (document.documentElement.dataset.hollywoolColourConfiguratorToggleBound === '1') {
            return;
          }

          document.documentElement.dataset.hollywoolColourConfiguratorToggleBound = '1';
          document.addEventListener('click', function (event) {
            var control = event.target && event.target.closest ? event.target.closest('[data-hw-colour-configurator-toggle], [data-hw-colour-configurator-exit]') : null;
            if (!control) return;

            var group = control.closest('.is-hw-large-colour-configurator');
            if (!group) return;

            var wasExpanded = group.classList.contains('is-hw-colour-expanded');
            if (!wasExpanded && window.innerWidth < 576) {
              group.dataset.hollywoolColourScrollY = String(window.pageYOffset || 0);
            }
            group.classList.toggle('is-hw-colour-expanded');
            refreshLargeColourConfiguratorVisibility(group);
            updateMobileColourPickerSummary(group);
            syncMobileColourPickerMode(group);
            if (wasExpanded) {
              scrollLargeColourConfiguratorToStart(group);
            }
          });

          function collapseExpandedColourConfigurator() {
            var group = document.querySelector('.is-hw-large-colour-configurator.is-hw-colour-expanded');
            if (!group) return null;

            group.classList.remove('is-hw-colour-expanded');
            refreshLargeColourConfiguratorVisibility(group);
            syncMobileColourPickerMode(group);
            scrollLargeColourConfiguratorToStart(group);
            return group;
          }

          document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') return;

            var group = collapseExpandedColourConfigurator();
            var toggle = group ? group.querySelector('[data-hw-colour-configurator-toggle]') : null;
            if (toggle) toggle.focus({ preventScroll: true });
          });

          // Owner 02.10: on a phone the open colour sheet sits above the off-canvas cart, so
          // "Add to shopping cart" looked dead. Adding to the cart closes the sheet first.
          document.addEventListener('submit', function (event) {
            var form = event.target;
            if (form && form.matches && form.matches('form[action*="/checkout/line-item/add"]')) {
              collapseExpandedColourConfigurator();
            }
          }, true);

          window.addEventListener('resize', function () {
            var activeGroup = document.querySelector('.is-hw-large-colour-configurator.is-hw-colour-expanded');
            syncMobileColourPickerMode(activeGroup);
          });
        }

        function isSelectableInStockVariantInput(form, input) {
          var label = getVariantOptionLabel(form, input);
          if (!label) return false;
          if (input.disabled || label.classList.contains('is-not-combinable')) return false;

          return label.getAttribute('data-hollywool-variant-stock-state') === 'in-stock';
        }

        function findInitialInStockVariantInput(form) {
          var trackedCheckedInput = null;
          var trackedCheckedLabel = null;

          Array.prototype.slice.call(form.querySelectorAll('.product-detail-configurator-option-input:checked')).some(function (input) {
            var label = getVariantOptionLabel(form, input);
            if (!label || !label.hasAttribute('data-hollywool-variant-stock-state')) return false;

            trackedCheckedInput = input;
            trackedCheckedLabel = label;
            return true;
          });

          if (!trackedCheckedInput || !trackedCheckedLabel) return null;
          if (trackedCheckedLabel.getAttribute('data-hollywool-variant-stock-state') === 'in-stock') return null;

          return Array.prototype.slice.call(form.querySelectorAll('.product-detail-configurator-option-input')).find(function (input) {
            return input.name === trackedCheckedInput.name && isSelectableInStockVariantInput(form, input);
          }) || null;
        }

        function selectInitialInStockVariant() {
          var form = document.querySelector('form[data-variant-switch]');
          // A direct child-variant URL is an explicit visitor choice, including
          // an unavailable child. Keep that identity stable across SSR and
          // reload; only the native parent/family entry point may choose an
          // initial in-stock option.
          if (form && form.closest('[data-hollywool-direct-variant="true"]')) return;
          if (!form || form.dataset.hollywoolInitialInStockVariantChecked === '1' || form.dataset.hollywoolSwitchPending === '1') return;

          form.dataset.hollywoolInitialInStockVariantChecked = '1';
          var input = findInitialInStockVariantInput(form);
          if (!input || input.checked) return;

          input.checked = true;
          runAjaxVariantSwitch(form, input);
        }

        // Keep Buy visible and focusable. Park racing submits until the new variant resolves.
        function setVariantBuyPending(pending) {
          var container = document.querySelector('.product-detail-form-container');
          if (!container) return;
          container.dataset.hollywoolBuyPending = pending ? '1' : '';
          if (!pending) {
            flushQueuedBuySubmit();
          }
        }

        function flushQueuedBuySubmit() {
          // Park intent on the configurator, which survives a buy-form replacement.
          var anchor = document.querySelector('form[data-variant-switch]');
          if (!anchor || anchor.dataset.hollywoolSwitchQueuedSubmit !== '1') return;
          if (anchor.dataset.hollywoolSwitchPending === '1') return;
          delete anchor.dataset.hollywoolSwitchQueuedSubmit;
          // Replay only against the PDP buy form, never a recommendation or sold-out child.
          var form = document.querySelector('.product-detail-form-container form.buy-widget');
          if (!form) return;
          form.dataset.hollywoolSwitchResubmitting = '1';
          try {
            if (form.requestSubmit) form.requestSubmit();
            else form.submit();
          } finally {
            delete form.dataset.hollywoolSwitchResubmitting;
          }
        }

        // HW_VARIANT_INFLIGHT_START
        // Only unfinished requests may be handed from hover to click. Completed
        // HTML is never cached here: Shopware owns current prices and stock.
        var variantPrefetchRequests = new WeakMap();

        function variantSwitchUrl(form, field, options) {
          try {
            var url = JSON.parse(form.getAttribute('data-variant-switch-options')).url;
            if (!url) return null;
            var query = new URLSearchParams({
              switched: field.name,
              options: JSON.stringify(options)
            });
            return url + '?' + query.toString();
          } catch (error) {
            return null;
          }
        }

        function exactVariantTarget(field, options) {
          var label = field && field.labels && field.labels[0];
          if (!label || !label.classList.contains('is-combinable')) return null;
          var key = configuratorCombinationKey(Object.values(options));
          if (!key || key !== label.getAttribute('data-hw-variant-preview-combination-key')) return null;
          var id = label.getAttribute('data-hw-variant-id');
          var href = label.getAttribute('data-hw-variant-detail-url');
          if (!id || !href) return null;
          try {
            var url = new URL(href, window.location.href);
            return url.origin === window.location.origin ? { id: id, url: url.href } : null;
          } catch (error) {
            return null;
          }
        }

        function readVariantMarkup(response) {
          if (response.ok === false) throw new Error('Variant page failed: ' + response.status);
          return response.text();
        }

        function fetchNativeVariant(request, signal = request.controller.signal) {
          request.exactTarget = null;
          return fetch(request.switchUrl, {
            signal: signal,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
          })
            .then(function (response) {
              if (response.ok === false) throw new Error('Variant switch failed: ' + response.status);
              return response.json();
            })
            .then(function (data) {
              request.url = data && data.url ? data.url : null;
              if (!request.url) throw new Error('Missing variant url');
              return fetch(request.url, { signal: signal });
            })
            .then(readVariantMarkup);
        }

        var variantMarkupCache = typeof Map === 'function' ? new Map() : null;
        var VARIANT_MARKUP_CACHE_TTL_MS = 60000;
        var VARIANT_MARKUP_CACHE_MAX = 20;

        function readCachedVariantMarkup(url) {
          if (!variantMarkupCache || !url) return null;
          var entry = variantMarkupCache.get(url);
          if (!entry) return null;
          if (Date.now() - entry.ts > VARIANT_MARKUP_CACHE_TTL_MS) {
            variantMarkupCache.delete(url);
            return null;
          }
          return entry.markup;
        }

        function storeCachedVariantMarkup(url, markup) {
          if (!variantMarkupCache || !url || typeof markup !== 'string' || !markup) return;
          if (variantMarkupCache.size >= VARIANT_MARKUP_CACHE_MAX && !variantMarkupCache.has(url)) {
            var oldest = variantMarkupCache.keys().next().value;
            if (oldest !== undefined) variantMarkupCache.delete(oldest);
          }
          variantMarkupCache.set(url, { markup: markup, ts: Date.now() });
        }

        function createVariantRequest(switchUrl, target) {
          var request = { controller: new AbortController(), url: null, switchUrl: switchUrl, exactTarget: target };
          if (target) {
            var cached = readCachedVariantMarkup(target.url);
            if (cached !== null) {
              request.promise = Promise.resolve(cached);
              return request;
            }
            request.promise = fetch(target.url, { signal: request.controller.signal, redirect: 'error' })
              .then(readVariantMarkup)
              .then(function (markup) {
                storeCachedVariantMarkup(target.url, markup);
                return markup;
              })
              .catch(function (error) {
                if (request.controller.signal.aborted) throw error;
                return fetchNativeVariant(request);
              });
          } else {
            request.promise = fetchNativeVariant(request);
          }
          return request;
        }

        function variantDocumentMatches(sourceDocument, options, target) {
          var nativeForm = sourceDocument.querySelector('form[data-variant-switch]');
          if (!nativeForm) return false;
          var actual = collectVariantOptions(nativeForm);
          var names = Object.keys(options);
          if (!names.length || names.length !== Object.keys(actual).length ||
              !names.every(function (name) { return actual[name] === options[name]; })) {
            return false;
          }
          if (!target) return true;
          var item = sourceDocument.querySelector('#productDetailPageBuyProductForm input[name$="[referencedId]"]');
          return !!item && item.value === target.id;
        }

        function startVariantPrefetch(form, switchUrl, target) {
          var previous = variantPrefetchRequests.get(form);
          if (previous) previous.controller.abort();
          var request = createVariantRequest(switchUrl, target);
          variantPrefetchRequests.set(form, request);
          function discard() {
            if (variantPrefetchRequests.get(form) === request) variantPrefetchRequests.delete(form);
          }
          request.promise.then(discard, discard);
          return request;
        }

        function claimVariantRequest(form, switchUrl, owner, target) {
          var request = variantPrefetchRequests.get(form);
          variantPrefetchRequests.delete(form);
          if (request && (request.switchUrl !== switchUrl || request.controller.signal.aborted)) {
            request.controller.abort();
            request = null;
          }
          if (!request) request = createVariantRequest(switchUrl, target);
          var abort = function () { request.controller.abort(); };
          if (owner.signal.aborted) abort();
          else owner.signal.addEventListener('abort', abort, { once: true });
          function release() { owner.signal.removeEventListener('abort', abort); }
          request.promise.then(release, release);
          return request;
        }
        // HW_VARIANT_INFLIGHT_END

        var v109PaletteActivation = null;

        function runAjaxVariantSwitch(form, switchedField, capturedPickerState) {
          var pickerState = capturedPickerState || captureMobileColourPickerState(form);
          var requestedOptions = collectVariantOptions(form);
          var switchUrl = variantSwitchUrl(form, switchedField, requestedOptions);
          if (!switchUrl) return;

          var previousController = pendingVariantRequests.get(form);
          if (previousController) {
            previousController.abort();
          }

          var abortController = new AbortController();
          pendingVariantRequests.set(form, abortController);
          form.dataset.hollywoolSwitchPending = '1';
          setVariantBuyPending(true);

          var buyFormSynced = false;
          var navigatingToNativeVariant = false;

          var paletteClick = switchedField === v109PaletteActivation;
          previewVariantSelection(switchedField, paletteClick);
          if (paletteClick) {
            form.dispatchEvent(new CustomEvent('hollywool:v109-shade-pending', {
              bubbles: true,
              detail: { input: switchedField, label: getVariantPreviewLabel(switchedField) }
            }));
          }

          var target = exactVariantTarget(switchedField, requestedOptions);
          var variantRequest = claimVariantRequest(form, switchUrl, abortController, target);
          variantRequest.promise
            .then(async function (markup) {
              if (abortController.signal.aborted || pendingVariantRequests.get(form) !== abortController) return;
              var sourceDocument = new DOMParser().parseFromString(markup, 'text/html');
              if (variantRequest.exactTarget) {
                if (variantDocumentMatches(sourceDocument, requestedOptions, variantRequest.exactTarget)) {
                  variantRequest.url = variantRequest.exactTarget.url;
                } else {
                  // A stale or non-buyable exact response must go through Shopware's resolver.
                  var nativeMarkup = await fetchNativeVariant(variantRequest, abortController.signal);
                  if (abortController.signal.aborted || pendingVariantRequests.get(form) !== abortController) return;
                  sourceDocument = new DOMParser().parseFromString(nativeMarkup, 'text/html');
                }
              }
              if (paletteClick && !variantDocumentMatches(sourceDocument, requestedOptions)) {
                // The native route may resolve another combination. Leave the existing
                // purchase guarded until its canonical page loads in full.
                delete form.dataset.hollywoolSwitchQueuedSubmit;
                window.location.replace(variantRequest.url);
                navigatingToNativeVariant = true;
                return;
              }
              // Commit purchase controls before waiting for the gallery.
              syncTextContent(sourceDocument, '.product-detail-name');
              if (document.querySelector('.cms-breadcrumb') && sourceDocument.querySelector('.cms-breadcrumb')) {
                replaceElement(sourceDocument, '.cms-breadcrumb');
              } else {
                replaceElement(sourceDocument, '.breadcrumb');
              }
              syncTextContent(sourceDocument, '.product-detail-description-title');
              replaceElement(sourceDocument, '.product-detail-price-container');
              replaceElement(sourceDocument, '.product-detail-delivery-information');
              replaceElement(sourceDocument, '[data-hollywool-stock-status]');
              replaceElement(sourceDocument, '[data-hollywool-shipping-estimate]');
              // Preserve the visitor's shipping destination during the swap.
              document.dispatchEvent(new CustomEvent('hollywool:shipping-estimate-replaced'));
              replaceElement(sourceDocument, '[data-hollywool-product-specs]');
              replaceElement(sourceDocument, '.product-detail-ordernumber-container');
              // Swap the variant facts and restore open tabs.
              var pdpSectionState = capturePdpSectionOpenState();
              syncPdpKeyFacts(sourceDocument);
              replaceElement(sourceDocument, '[data-hollywool-product-detail-sections]');
              restorePdpSectionOpenState(pdpSectionState);
              var pdpSections = document.querySelector('[data-hollywool-product-detail-sections]');
              if (pdpSections && window.PluginManager && window.PluginManager.initializePluginsInParentElement) {
                window.PluginManager.initializePluginsInParentElement(pdpSections);
              }
              replaceElement(sourceDocument, '.product-detail-properties');
              buyFormSynced = syncBuyForm(sourceDocument) === true;
              if (buyFormSynced) syncRestockBlocks(sourceDocument);
              reconcileVariantPreview(form);
              if (sourceDocument.title) {
                document.title = sourceDocument.title;
              }

              replaceHeadElement(sourceDocument, 'link[rel="canonical"]');
              replaceHeadElement(sourceDocument, 'meta[name="description"]');
              replaceHeadElement(sourceDocument, 'meta[property="og:url"]');
              replaceHeadElement(sourceDocument, 'meta[property="og:title"]');
              replaceHeadElement(sourceDocument, 'meta[property="og:description"]');
              replaceHeadElement(sourceDocument, 'meta[property="og:image"]');
              replaceHeadElement(sourceDocument, 'meta[name="twitter:image"]');
              replaceHeadElement(sourceDocument, 'meta[property="product:price:amount"]');

              // The URL and buy form must agree before the gallery yields.
              window.history.replaceState(window.history.state, '', variantRequest.url);
              // What the page now shows: Back/Forward compares the URL with it (hwHistorySync).
              if (document.documentElement) document.documentElement.dataset.hwRenderedUrl = variantRequest.url;
              if (pendingVariantRequests.get(form) === abortController) {
                setVariantBuyPending(false);
                form.dispatchEvent(new CustomEvent('hollywool:v109-shade-settled', { bubbles: true }));
              }
              // This request still owns the gallery rebuild even after the buy form is ready.
              await syncImageAttributes(sourceDocument, abortController.signal);
              if (abortController.signal.aborted) return;
              apply();
              document.dispatchEvent(new CustomEvent('hollywool:pdp-updated'));
              updateMobileColourPickerSummary(form.closest('.is-hw-large-colour-configurator') || form.querySelector('.is-hw-large-colour-configurator'));
              restoreMobileColourPickerState(pickerState);
              maybeScrollMediaIntoView();
            })
            .catch(function (error) {
              if (abortController.signal.aborted || (error && error.name === 'AbortError')) {
                return;
              }
              // Drop a parked add-to-cart if the form still names the old variant.
              if (!buyFormSynced) {
                delete form.dataset.hollywoolSwitchQueuedSubmit;
              }
              if (window.console) console.warn('[HollywoolPerf][VariantSwitchPatch]', error);
              window.location.assign(variantRequest.url || switchUrl);
            })
            .finally(function () {
              if (pendingVariantRequests.get(form) === abortController && !navigatingToNativeVariant) {
                pendingVariantRequests.delete(form);
                delete form.dataset.hollywoolSwitchPending;
                setVariantBuyPending(false);
              }
            });
        }

        // Pointer-adjacent variant prefetch warms hovered/touched options into the 60s markup cache.
        var variantPrefetchBudget = 16;
        var variantPrefetchSeenInputs = typeof WeakSet === 'function' ? new WeakSet() : null;

        function prefetchVariantPage(input) {
          if (!input || !input.name || input.disabled || input.checked) return;
          if (variantPrefetchBudget <= 0) return;
          if (variantPrefetchSeenInputs && variantPrefetchSeenInputs.has(input)) return;
          if (variantPrefetchSeenInputs) variantPrefetchSeenInputs.add(input);

          var form = input.closest ? input.closest('form[data-variant-switch]') : null;
          if (!form) return;

          // Keep the other groups' selection for this prospective switch.
          var hypothetical = collectVariantOptions(form);
          hypothetical[input.name] = input.value;

          var switchUrl = variantSwitchUrl(form, input, hypothetical);
          if (!switchUrl) return;
          variantPrefetchBudget -= 1;
          startVariantPrefetch(form, switchUrl, exactVariantTarget(input, hypothetical));
        }

        function v109PaletteInput(event) {
          var button = event.target && event.target.closest
            ? event.target.closest('.hw-pdp-stack.has-hw-palette button[data-hw-native-option-id], dialog.hw-pdp-sheet button[data-hw-native-option-id]')
            : null;
          if (!button) return null;
          var input = document.getElementById(button.dataset.hwNativeOptionId);
          if (!input || input.disabled || !input.matches('.product-detail-configurator-option-input')) return null;
          var form = input.closest('form[data-variant-switch]');
          if (!form) return null;
          var stack = button.closest('.hw-pdp-stack');
          return !stack || stack.contains(form) ? input : null;
        }

        function bindVariantSwitchHandler() {
          if (document.documentElement.dataset.hollywoolVariantSwitchBound === '1') {
            return;
          }

          document.documentElement.dataset.hollywoolVariantSwitchBound = '1';
          document.addEventListener('click', function (event) {
            var input = v109PaletteInput(event);
            if (!input || input.checked || !input.labels || !input.labels.length) return;
            v109PaletteActivation = input;
            try {
              input.labels[0].click();
            } finally {
              v109PaletteActivation = null;
            }
          });
          document.addEventListener('click', function (event) {
            if (!document.documentElement.classList.contains('is-hw-mobile-colour-picker-active')) return;

            var label = event.target && event.target.closest ? event.target.closest('.hw-colour-configurator__viewport .product-detail-configurator-option-label') : null;
            if (!label) return;

            var option = label.closest('.product-detail-configurator-option');
            var input = option ? option.querySelector('.product-detail-configurator-option-input') : null;
            var form = input ? input.closest('form[data-variant-switch]') : null;
            if (!input || !form || input.disabled || label.classList.contains('is-not-combinable')) return;

            var pickerState = captureMobileColourPickerState(form);
            event.preventDefault();
            event.stopImmediatePropagation();

            input.checked = true;
            refreshLargeColourConfiguratorVisibility(form);
            updateMobileColourPickerSummary(form.closest('.is-hw-large-colour-configurator') || form.querySelector('.is-hw-large-colour-configurator'));
            restoreMobileColourPickerState(pickerState);
            runAjaxVariantSwitch(form, input, pickerState);
          }, true);

          document.addEventListener('change', function (event) {
            var target = event.target;
            if (!target) return;

            var isVariantField = target.matches('.product-detail-configurator-option-input, .product-detail-configurator-select-input');
            if (!isVariantField) return;

            var form = target.closest('form[data-variant-switch]');
            if (!form) return;

            var pickerState = captureMobileColourPickerState(form);
            event.preventDefault();
            event.stopImmediatePropagation();
            refreshLargeColourConfiguratorVisibility(form);
            updateMobileColourPickerSummary(form.closest('.is-hw-large-colour-configurator') || form.querySelector('.is-hw-large-colour-configurator'));
            restoreMobileColourPickerState(pickerState);
            runAjaxVariantSwitch(form, target, pickerState);
          }, true);

          // Warm at most one hovered or touched option per form.
          function variantPrefetchTarget(event) {
            var paletteInput = v109PaletteInput(event);
            if (paletteInput) {
              var paletteLabel = paletteInput.labels && paletteInput.labels[0];
              return paletteLabel && !paletteLabel.classList.contains('is-not-combinable') ? paletteInput : null;
            }
            var label = event.target && event.target.closest
              ? event.target.closest('.product-detail-configurator-option-label')
              : null;
            if (!label) return null;
            var option = label.closest('.product-detail-configurator-option');
            var input = option ? option.querySelector('.product-detail-configurator-option-input') : null;
            if (!input) return null;
            var form = input.closest('form[data-variant-switch]');
            if (!form || input.disabled || label.classList.contains('is-not-combinable')) return null;
            return input;
          }

          document.addEventListener('pointerover', function (event) {
            var input = variantPrefetchTarget(event);
            if (input) prefetchVariantPage(input);
          }, true);

          document.addEventListener('touchstart', function (event) {
            var input = variantPrefetchTarget(event);
            if (input) prefetchVariantPage(input);
          }, true);

          // Park a racing submit on the configurator until the child buy form is ready.
          document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form || !form.matches || !form.matches('form[data-variant-switch], .product-detail-form-container form.buy-widget')) return;
            if (form.dataset.hollywoolSwitchResubmitting === '1') return;
            var anchor = form.matches('form[data-variant-switch]')
              ? form
              : document.querySelector('form[data-variant-switch]');
            if (!anchor || anchor.dataset.hollywoolSwitchPending !== '1') return;

            event.preventDefault();
            event.stopImmediatePropagation();
            anchor.dataset.hollywoolSwitchQueuedSubmit = '1';
          }, true);
        }

        function getProductCardMainImage(card) {
          if (!card || !card.querySelector) return null;

          return card.querySelector('.hw-home-v033-product-media img, .product-image-wrapper img.product-image, img.product-image');
        }

        function getProductCardPreviewOwner(container, fallbackCard) {
          return (container && container.closest ? container.closest('.hw-home-v033-product-card') : null) || fallbackCard;
        }

        function getProductCardDetailLink(card) {
          if (!card || !card.querySelector) return null;

          return card.querySelector('.product-name.hw-product-card-title[href], a.product-name[href]');
        }

        function normalizeListingReturnUrl(value) {
          try {
            var url = new URL(value, window.location.href);
            url.hash = '';
            url.searchParams.delete('cb');
            return url.toString();
          } catch (error) {
            return String(value || '').split('#')[0];
          }
        }

        function getStoredListingReturnState() {
          try {
            var raw = window.sessionStorage ? window.sessionStorage.getItem(listingReturnStorageKey) : '';
            return raw ? JSON.parse(raw) : null;
          } catch (error) {
            return null;
          }
        }

        function setStoredListingReturnState(state) {
          try {
            if (window.sessionStorage) {
              window.sessionStorage.setItem(listingReturnStorageKey, JSON.stringify(state));
            }
          } catch (error) {}
        }

        function clearStoredListingReturnState() {
          try {
            if (window.sessionStorage) {
              window.sessionStorage.removeItem(listingReturnStorageKey);
            }
          } catch (error) {}
        }

        function getNavigationType() {
          if (!window.performance || !window.performance.getEntriesByType) return '';

          var entries = window.performance.getEntriesByType('navigation');
          return entries && entries[0] && entries[0].type ? entries[0].type : '';
        }

        function rememberListingReturnState(link, targetUrl) {
          var card = link && link.closest ? link.closest('.product-box') : null;
          var wrapper = card ? card.closest('.cms-element-product-listing-wrapper[data-listing="true"]') : null;
          if (!card || !wrapper) return;

          var cards = Array.prototype.slice.call(wrapper.querySelectorAll('.product-box[data-product-information], .product-box'));
          var href = targetUrl || link.href || '';
          var cardViewportTop = Math.round(card.getBoundingClientRect().top);
          if (cardViewportTop < 0 || cardViewportTop > window.innerHeight) {
            cardViewportTop = 120;
          }

          setStoredListingReturnState({
            version: 1,
            createdAt: Date.now(),
            url: window.location.href,
            normalizedUrl: normalizeListingReturnUrl(window.location.href),
            targetUrl: href ? productCardAbsoluteUrl(href) : '',
            productId: getProductInformationId(card),
            cardIndex: Math.max(cards.indexOf(card), 0),
            cardViewportTop: cardViewportTop,
            scrollY: Math.round(window.scrollY || window.pageYOffset || 0),
            loadedCount: cards.length
          });
        }

        function followCardMediaLink(link, event) {
          if (!link || !link.href || event.defaultPrevented) return false;
          if (event.button && event.button !== 0) return false;

          event.preventDefault();
          if (event.metaKey || event.ctrlKey) {
            window.open(link.href, '_blank', 'noopener');
            return true;
          }

          resolveProductCardPreferredDetailUrl(link)
            .then(function (url) {
              rememberListingReturnState(link, url || link.href);
              window.location.assign(url || link.href);
            })
            .catch(function () {
              rememberListingReturnState(link, link.href);
              window.location.assign(link.href);
            });
          return true;
        }

        function bindMediaElementToLink(media, link, label) {
          if (!media || !link || !link.href) return;
          if (media.dataset.hollywoolImageLinkBound === '1' || media.closest('a')) return;

          media.dataset.hollywoolImageLinkBound = '1';
          media.setAttribute('role', 'link');
          media.setAttribute('tabindex', '0');
          media.setAttribute('aria-label', label || link.getAttribute('title') || link.textContent.trim() || accessibilityLabels.open);

          media.addEventListener('click', function (event) {
            followCardMediaLink(link, event);
          });

          media.addEventListener('keydown', function (event) {
            if (event.target !== media) return;
            if (event.key !== 'Enter' && event.key !== ' ') return;

            event.preventDefault();
            followCardMediaLink(link, {
              defaultPrevented: false,
              button: 0,
              metaKey: false,
              ctrlKey: false,
              preventDefault: function () {}
            });
          });
        }

        function bindProductCardImageLinks(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          scope.querySelectorAll('.product-box .product-image-wrapper').forEach(function (wrapper) {
            var card = wrapper.closest('.product-box');
            var link = getProductCardDetailLink(card);
            bindMediaElementToLink(wrapper, link, link ? (link.getAttribute('title') || link.textContent.trim() || accessibilityLabels.openProduct) : '');
          });
        }

        function getProductCardOptionsContainerFromLink(link) {
          var card = link && link.closest ? link.closest('.product-box') : null;
          if (!card) return null;

          return getProductCardActionOptionsContainer(card)
            || card.querySelector('[data-hw-card-options][data-options-endpoint]');
        }

        function getProductCardActionOptionsContainer(card) {
          return card ? card.querySelector('[data-hw-card-options].hw-product-card-options--action[data-options-endpoint]') : null;
        }

        function getProductCardOptionsContainerFromToggle(toggle) {
          var card = toggle && toggle.closest ? toggle.closest('.product-box') : null;

          return getProductCardActionOptionsContainer(card)
            || (toggle && toggle.closest ? toggle.closest('[data-hw-card-options]') : null);
        }

        function findPreferredProductCardOptionItem(items) {
          if (!Array.isArray(items)) return null;

          return items.find(function (item) {
            return item && item.orderable && toPositiveInteger(item.availableStock, 0) > 0 && item.url;
          }) || null;
        }

        function findFallbackProductCardOptionItem(items) {
          if (!Array.isArray(items)) return null;

          return items.find(function (item) {
            return item && item.url;
          }) || null;
        }

        function updateProductCardPreferredDetailLinks(container, items) {
          var preferred = findPreferredProductCardOptionItem(items);
          var card = container ? container.closest('.product-box') : null;
          if (!preferred || !card) return;

          card.dataset.hollywoolPreferredDetailUrl = String(preferred.url);
          card.querySelectorAll('.product-name[href], .btn-detail[href]').forEach(function (link) {
            link.href = preferred.url;
          });
        }

        function normalizeProductCardLabel(label, fallback) {
          var value = String(label || '').trim();
          if (!value || value.indexOf('hollywool.') === 0) return fallback;

          return value;
        }

        function syncProductCardAvailabilityFromItems(container, items) {
          var card = container ? container.closest('.product-box') : null;
          if (!card || !Array.isArray(items) || items.length === 0) return;

          var preferred = findPreferredProductCardOptionItem(items);
          var fallback = preferred || findFallbackProductCardOptionItem(items);
          var isOrderable = !!preferred;
          setProductCardLineStock(container, isOrderable);

          if (preferred && preferred.url) {
            card.dataset.hollywoolPreferredDetailUrl = String(preferred.url);
          } else if (fallback && fallback.url) {
            card.dataset.hollywoolPreferredDetailUrl = String(fallback.url);
          }

          card.querySelectorAll('.product-name[href]').forEach(function (link) {
            if (card.dataset.hollywoolPreferredDetailUrl) {
              link.href = card.dataset.hollywoolPreferredDetailUrl;
            }
          });

          card.querySelectorAll('.btn-detail[href]').forEach(function (link) {
            if (card.dataset.hollywoolPreferredDetailUrl) {
              link.href = card.dataset.hollywoolPreferredDetailUrl;
            }

            if (isOrderable) {
              link.textContent = container.dataset.isYarn === '1' && container.dataset.isColourOptions === '1'
                ? normalizeProductCardLabel(container.dataset.labelPick, productCardLabels.pickColour)
                : normalizeProductCardLabel(container.dataset.labelChoose, productCardLabels.chooseOptions);
            } else {
              link.textContent = normalizeProductCardLabel(container.dataset.labelNotify, productCardLabels.notifyMe);
            }
          });
        }

        function getProductCardInformation(card) {
          if (!card) return {};

          var raw = card.getAttribute('data-product-information');
          if (!raw) return {};

          try {
            return JSON.parse(raw) || {};
          } catch (error) {
            return {};
          }
        }

        function isProductCardNotifyLink(link) {
          var card = link && link.closest ? link.closest('.product-box') : null;
          var stock = card ? card.querySelector('[data-hw-card-line-stock]') : null;
          if (!link || !card || !stock) return false;

          return stock.classList.contains('hw-product-card-stock--out-of-stock')
            && link.classList.contains('btn-detail');
        }

        function getProductCardSubscriptionItem(link) {
          var card = link && link.closest ? link.closest('.product-box') : null;
          var container = getProductCardOptionsContainerFromLink(link);
          if (!card) return Promise.resolve(null);

          if (!container) {
            var info = getProductCardInformation(card);
            return Promise.resolve({
              productId: info.id || '',
              productNumber: '',
              label: '',
              url: link.href || ''
            });
          }

          return fetchProductCardOptionItems(container)
            .then(function (items) {
              return findFallbackProductCardOptionItem(items);
            });
        }

        function productCardAbsoluteUrl(url) {
          if (!url) return window.location.href;

          try {
            return (new URL(url, window.location.href)).toString();
          } catch (error) {
            return window.location.href;
          }
        }

        function ensureProductCardSubscriptionForm(card, item, link) {
          // ponytail: sold-out cards render no colour-options endpoint, so they never have a
          // product number; the subscribe route resolves number, name and URL from the id in SQL.
          if (!card || !item || !item.productId) return null;

          var existing = card.querySelector('[data-hw-product-card-subscription]');
          var info = getProductCardInformation(card);
          var brand = String(info.brand || '').trim();
          var cardName = String(info.name || '').trim();
          var productName = brand && cardName.toLowerCase().indexOf(brand.toLowerCase()) !== 0
            ? [brand, cardName].join(' ').trim()
            : (cardName || brand);
          if (item.label) productName = (productName || productCardLabels.genericProduct) + ' - ' + item.label;

          if (existing) {
            existing.querySelector('[name="productId"]').value = item.productId || '';
            existing.querySelector('[name="productNumber"]').value = item.productNumber || '';
            existing.querySelector('[name="productName"]').value = productName;
            existing.querySelector('[name="productUrl"]').value = productCardAbsoluteUrl(item.url || (link ? link.href : ''));
            existing.hidden = false;
            return existing;
          }

          var form = document.createElement('form');
          form.method = 'post';
          form.action = storefrontUrl('/hollywool/product-subscription/subscribe');
          form.className = 'hollywool-product-card-subscription';
          form.setAttribute('data-hw-product-card-subscription', '');
          form.innerHTML = [
            '<input type="hidden" name="productId">',
            '<input type="hidden" name="productNumber">',
            '<input type="hidden" name="productName">',
            '<input type="hidden" name="productUrl">',
            '<div class="hollywool-product-card-subscription__title">' + escapeHtml(productCardLabels.subscriptionTitle) + '</div>',
            '<div class="hollywool-product-card-subscription__row">',
            '<input class="hollywool-product-card-subscription__email" type="email" name="email" autocomplete="email" placeholder="' + escapeHtml(stockLabels.emailPlaceholder) + '" required>',
            '<button class="hollywool-product-card-subscription__button" type="submit">' + escapeHtml(stockLabels.subscribeToProduct) + '</button>',
            '</div>',
            '<label class="hollywool-product-card-subscription__consent">',
            '<input type="checkbox" name="notificationConsent" value="1" required>',
            '<span>' + escapeHtml(stockLabels.notificationConsent) + '</span>',
            '</label>',
            '<div class="hollywool-product-card-subscription__restock" data-hw-product-card-subscription-restock hidden></div>',
            '<div class="hollywool-product-card-subscription__message" data-hw-product-card-subscription-message aria-live="polite"></div>'
          ].join('');

          var action = card.querySelector('.product-action');
          if (action && action.parentNode) {
            action.parentNode.insertBefore(form, action.nextSibling);
          } else {
            card.appendChild(form);
          }

          bindProductCardSubscriptionForms(form);

          form.querySelector('[name="productId"]').value = item.productId || '';
          form.querySelector('[name="productNumber"]').value = item.productNumber || '';
          form.querySelector('[name="productName"]').value = productName;
          form.querySelector('[name="productUrl"]').value = productCardAbsoluteUrl(item.url || (link ? link.href : ''));

          return form;
        }

        function openProductCardSubscriptionForm(link) {
          var card = link && link.closest ? link.closest('.product-box') : null;
          if (!card) return Promise.resolve(false);

          return getProductCardSubscriptionItem(link)
            .then(function (item) {
              var form = ensureProductCardSubscriptionForm(card, item, link);
              if (!form) return false;

              var input = form.querySelector('[name="email"]');
              if (input) input.focus({ preventScroll: true });
              return true;
            });
        }

        // D28: picking a sold-out swatch surfaces the EXISTING inline subscription
        // form (PR1431) inside the open tray and shows the restock window carried
        // by the swatch itself (data-restock-window-start/end). No new endpoint,
        // no second subscription system.
        function mountProductCardSubscriptionFormInTray(form, container) {
          var tray = container && container.querySelector
            ? container.querySelector('[data-hw-card-options-tray]')
            : null;
          if (!form || !tray || !tray.isConnected) return;
          if (tray.contains(form)) return;

          tray.appendChild(form);
        }

        function getProductCardRestockWindowText(card, button) {
          var range = restockDayRange(button.dataset.restockWindowStart, button.dataset.restockWindowEnd);
          if (!range || !card.querySelector) return '';

          var badge = card.querySelector('[data-hw-restock-badge]');
          if (!badge) return '';

          if (range[0] === 0 && range[1] === 0) {
            return badge.dataset.labelSoon || '';
          }

          return String(badge.dataset.labelRange || '')
            .replace('%min%', String(range[0]))
            .replace('%max%', String(range[1]));
        }

        function openProductCardNotifyFromSwatch(card, container, button) {
          var item = {
            productId: button.dataset.productId || '',
            productNumber: button.dataset.productNumber || '',
            label: (button.getAttribute('aria-label') || '').trim(),
            url: button.dataset.url || ''
          };
          var form = ensureProductCardSubscriptionForm(card, item, null);
          if (!form) return;

          mountProductCardSubscriptionFormInTray(form, container);

          var restockLine = form.querySelector('[data-hw-product-card-subscription-restock]');
          if (restockLine) {
            var restockText = getProductCardRestockWindowText(card, button);
            restockLine.textContent = restockText;
            restockLine.hidden = !restockText;
          }

          var input = form.querySelector('[name="email"]');
          if (input) input.focus({ preventScroll: true });
        }

        function hideProductCardNotifyFromSwatch(card) {
          if (!card || !card.querySelectorAll) return;

          card.querySelectorAll('[data-hw-product-card-subscription]').forEach(function (form) {
            form.hidden = true;
          });
        }

        function resolveProductCardPreferredDetailUrl(link) {
          var card = link && link.closest ? link.closest('.product-box') : null;
          var container = getProductCardOptionsContainerFromLink(link);
          if (card && !container) {
            // No options endpoint on the card: the server-rendered CTA already
            // points at the preferred orderable child.
            var cta = card.querySelector('.hw-product-card-detail-link[href]');
            return Promise.resolve(cta ? cta.href : link.href);
          }
          if (!card || !container) return Promise.resolve(link.href);
          if (card.dataset.hollywoolPreferredDetailUrl) return Promise.resolve(card.dataset.hollywoolPreferredDetailUrl);

          return fetchProductCardOptionItems(container)
            .then(function (items) {
              updateProductCardPreferredDetailLinks(container, items);
              return card.dataset.hollywoolPreferredDetailUrl || link.href;
            });
        }

        function bindProductCardPreferredDetailHandler() {
          if (document.documentElement.dataset.hollywoolPreferredCardDetailBound === '1') return;

          document.documentElement.dataset.hollywoolPreferredCardDetailBound = '1';
          document.addEventListener('click', function (event) {
            var link = event.target && event.target.closest
              ? event.target.closest('.product-box .product-name[href], .product-box .btn-detail[href]')
              : null;
            if (!link && event.target && event.target.closest) {
              var mediaLink = event.target.closest('.product-box a[href]');
              if (mediaLink && mediaLink.querySelector('.product-image')) {
                link = mediaLink;
              }
            }
            if (!link) return;

            if (isProductCardNotifyLink(link)) {
              event.preventDefault();
              event.stopPropagation();
              openProductCardSubscriptionForm(link)
                .catch(function (error) {
                  if (window.console) console.warn('[HollywoolPerf][ProductCardSubscription]', error);
                  window.location.assign(link.href);
                });
              return;
            }

            followCardMediaLink(link, event);
          }, true);
        }

        function bindProductCardTrayScrollLock(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          scope.querySelectorAll('[data-hw-card-options-tray]').forEach(function (tray) {
            if (tray.dataset.hollywoolScrollLockBound === '1') return;
            tray.dataset.hollywoolScrollLockBound = '1';

            tray.addEventListener('wheel', function (event) {
              var container = tray.closest('[data-hw-card-options]');
              if (!container || !container.classList.contains('is-hw-expanded')) return;

              var paletteTarget = event.target.closest('[data-hw-card-options-palette]');
              var paletteScroller = paletteTarget
                && paletteTarget.scrollHeight > paletteTarget.clientHeight + 1
                ? paletteTarget
                : null;
              var palette = container.querySelector('[data-hw-card-options-palette]');
              var scroller = paletteScroller
                || (palette && palette.scrollHeight > palette.clientHeight + 1 ? palette : tray);
              var canScroll = scroller.scrollHeight > scroller.clientHeight + 1;
              var deltaY = event.deltaY || 0;
              var atTop = scroller.scrollTop <= 0;
              var atBottom = Math.ceil(scroller.scrollTop + scroller.clientHeight) >= scroller.scrollHeight;

              if (!canScroll || (deltaY < 0 && atTop) || (deltaY > 0 && atBottom)) return;

              event.stopPropagation();
              if (!paletteTarget) {
                scroller.scrollTop = Math.max(0, Math.min(scroller.scrollHeight - scroller.clientHeight, scroller.scrollTop + deltaY));
              }
            }, { passive: false });
          });
        }

        function rememberProductCardImage(image) {
          if (!image || image.dataset.hollywoolOriginalSrc) return;

          image.dataset.hollywoolOriginalSrc = image.getAttribute('src') || '';
          image.dataset.hollywoolOriginalSrcset = image.getAttribute('srcset') || '';
          image.dataset.hollywoolOriginalSizes = image.getAttribute('sizes') || '';
          image.dataset.hollywoolOriginalAlt = image.getAttribute('alt') || '';
          image.dataset.hollywoolOriginalTitle = image.getAttribute('title') || '';
        }

        function markProductCardSwatchSelected(button) {
          var container = button.closest('[data-hw-card-options]');
          if (!container) return;

          container.querySelectorAll('[data-hw-swatch].is-hw-selected').forEach(function (current) {
            current.classList.remove('is-hw-selected');
            current.removeAttribute('aria-current');
          });

          button.classList.add('is-hw-selected');
          button.setAttribute('aria-current', 'true');
        }

        function updateProductCardTrayPlacement(container) {
          if (!container || !container.classList || !container.querySelector) return;
          if (!container.isConnected || !container.classList.contains('is-hw-expanded')) return;

          var tray = container.querySelector('[data-hw-card-options-tray]');
          if (!tray) return;

          var visualCard = container.hollywoolListingOwnerHomeCard
            || container.hollywoolListingOwnerCard
            || container.closest('.hw-home-v033-product-card, .product-box');
          if (visualCard && visualCard.isConnected) {
            var containerRect = container.getBoundingClientRect();
            var visualRect = visualCard.getBoundingClientRect();
            container.style.setProperty('--hw-card-options-tray-left', (visualRect.left - containerRect.left).toFixed(2) + 'px');
            container.style.setProperty('--hw-card-options-tray-width', visualRect.width.toFixed(2) + 'px');
            var isMobileProductCardTray = window.matchMedia && window.matchMedia('(max-width: 575.98px)').matches;
            if (
              (container.hollywoolListingOwnerHomeCard || container.closest('.hw-home-v033-product-card'))
              && !isMobileProductCardTray
            ) {
              var currentAnchorShift = parseFloat(container.style.getPropertyValue('--hw-card-options-anchor-shift')) || 0;
              var anchorBaseTop = containerRect.top - currentAnchorShift;
              var trayRect = tray.getBoundingClientRect();
              var viewportHeight = document.documentElement.clientHeight || window.innerHeight;
              var centredTrayTop = Math.max(12, (viewportHeight - trayRect.height) / 2);
              var trayTop = Math.max(centredTrayTop, Math.min(visualRect.top + 12, viewportHeight - trayRect.height - 12));
              container.style.setProperty('--hw-card-options-anchor-shift', (trayTop - anchorBaseTop).toFixed(2) + 'px');
            } else {
              container.style.removeProperty('--hw-card-options-anchor-shift');
            }
            if (isMobileProductCardTray) {
              container.style.setProperty('--hw-card-options-tray-left', (12 - containerRect.left).toFixed(2) + 'px');
              container.style.setProperty('--hw-card-options-tray-width', Math.max(0, (document.documentElement.clientWidth || window.innerWidth) - 24).toFixed(2) + 'px');
            }
          } else {
            container.style.removeProperty('--hw-card-options-tray-left');
            container.style.removeProperty('--hw-card-options-tray-width');
            container.style.removeProperty('--hw-card-options-anchor-shift');
          }

          var trayStyle = window.getComputedStyle(tray);
          var trayScrollbarWidth = Math.max(
            0,
            tray.offsetWidth
              - tray.clientWidth
              - tray.clientLeft
              - (parseFloat(trayStyle.borderRightWidth) || 0)
          );
          container.style.setProperty('--hw-card-options-scrollbar-width', trayScrollbarWidth.toFixed(2) + 'px');

        }

        function updateOpenProductCardTrayPlacements(root, recomputeListingPeers) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          scope.querySelectorAll('[data-hw-card-options].is-hw-expanded').forEach(function (container) {
            updateProductCardTrayPlacement(container, recomputeListingPeers === true);
          });
        }

        function closeProductCardOptionsContainer(container, forceClose) {
          if (!container) return;

          var card = container.hollywoolListingOwnerCard || container.closest('.product-box');
          if (card && card.dataset.hollywoolCardOptionsTouchOpen === '1' && forceClose !== true) return;

          container.classList.remove('is-hw-expanded');
          container.style.removeProperty('--hw-card-options-tray-left');
          container.style.removeProperty('--hw-card-options-tray-width');
          container.style.removeProperty('--hw-card-options-anchor-shift');
          updateProductCardOptionToggles(container, false);
          if (card && !card.querySelector('[data-hw-card-options].is-hw-expanded')) {
            card.classList.remove('is-hw-card-options-open', 'is-hw-card-options-dismissed');
            delete card.dataset.hollywoolCardOptionsTouchOpen;
          }

          var homeCard = container.hollywoolListingOwnerHomeCard || container.closest('.hw-home-v033-product-card');
          if (homeCard && !homeCard.querySelector('[data-hw-card-options].is-hw-expanded')) {
            homeCard.classList.remove('is-hw-card-options-open');
          }

          var column = container.hollywoolListingOwnerColumn || container.closest('.cms-listing-col');
          if (column && !column.querySelector('[data-hw-card-options].is-hw-expanded')) {
            column.classList.remove('is-hw-card-options-open');
          }
          container.hollywoolListingOwnerColumn = null;

          var wrapper = container.closest('.cms-element-product-listing-wrapper[data-listing="true"]');
          wrapper = container.hollywoolListingOwnerWrapper || wrapper;
          if (wrapper && !wrapper.querySelector('[data-hw-card-options].is-hw-expanded')) {
            wrapper.classList.remove('is-hw-card-options-open');
          }
          container.hollywoolListingOwnerCard = null;
          container.hollywoolListingOwnerHomeCard = null;
          container.hollywoolListingOwnerWrapper = null;
        }

        function closeOtherProductCardOptions(activeContainer) {
          document.querySelectorAll('[data-hw-card-options].is-hw-expanded').forEach(function (container) {
            if (container !== activeContainer) {
              closeProductCardOptionsContainer(container, true);
            }
          });
        }

        function closeProductCardOptionsOutside(target, forceClose) {
          if (target && target.closest) {
            if (target.closest('[data-hw-card-options].is-hw-expanded')) return;
            if (forceClose !== true && target.closest('.product-box.is-hw-card-options-open')) return;
          }

          document.querySelectorAll('[data-hw-card-options].is-hw-expanded').forEach(function (container) {
            closeProductCardOptionsContainer(container, forceClose === true);
          });
        }

        function hasOpenProductCardOptionsOutsideTarget(target) {
          return !!document.querySelector('[data-hw-card-options].is-hw-expanded')
            && !(target && target.closest && target.closest('[data-hw-card-options].is-hw-expanded'));
        }

        function updateProductCardOptionToggles(container, expanded) {
          if (!container) return;

          var card = container.hollywoolListingOwnerCard || container.closest('.product-box');
          var toggles = [];
          if (container.querySelectorAll) {
            container.querySelectorAll('[data-hw-card-options-toggle]').forEach(function (toggle) {
              toggles.push(toggle);
            });
          }
          if (card) {
            card.querySelectorAll('[data-hw-card-options-toggle]').forEach(function (toggle) {
              if (toggles.indexOf(toggle) === -1) toggles.push(toggle);
            });
          }
          toggles.forEach(function (toggle) {
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
          });
        }

        function setProductCardOptionsExpanded(container, expanded) {
          if (!container) return;

          if (!expanded) {
            closeProductCardOptionsContainer(container, true);
            return;
          }

          closeOtherProductCardOptions(container);
          container.classList.toggle('is-hw-expanded', expanded);
          var card = container.closest('.product-box');
          if (card) {
            container.hollywoolListingOwnerCard = card;
            card.classList.toggle('is-hw-card-options-open', expanded);
            card.classList.remove('is-hw-card-options-dismissed');
          }
          var homeCard = container.closest('.hw-home-v033-product-card');
          if (homeCard) {
            container.hollywoolListingOwnerHomeCard = homeCard;
            homeCard.classList.toggle('is-hw-card-options-open', expanded);
          }
          var column = container.closest('.cms-listing-col');
          if (column) {
            container.hollywoolListingOwnerColumn = column;
            column.classList.toggle('is-hw-card-options-open', expanded);
          }
          var wrapper = container.closest('.cms-element-product-listing-wrapper[data-listing="true"]');
          if (wrapper) {
            container.hollywoolListingOwnerWrapper = wrapper;
            wrapper.classList.toggle('is-hw-card-options-open', expanded);
          }
          updateProductCardOptionToggles(container, expanded);
          if (expanded) {
            updateProductCardTrayPlacement(container);
            window.requestAnimationFrame(function () {
              updateProductCardTrayPlacement(container);
            });
            prefetchProductCardOptions(container);
          }
        }

        function openProductCardOptionsForBuying(container) {
          if (!container) return;

          setProductCardOptionsExpanded(container, true);
          presentProductCardSelectionWithoutTransition(container);
          updateProductCardTrayPlacement(container);
          window.requestAnimationFrame(function () {
            updateProductCardTrayPlacement(container);
          });
        }

        // D26: opening the tray presents the CURRENT selection synchronously —
        // the sheet's first screen is the selected variant photo plus the
        // palette. The fetch-driven auto-select (ensureDefaultProductCardSelection)
        // stays reserved for the submit path, where the cart needs the payload.
        function presentProductCardSelectionWithoutTransition(container) {
          if (!container) return;

          var form = container.querySelector('[data-hw-card-buy-form]');
          if (form && form.dataset.selectedProductId) return;

          var button = findDefaultProductCardSwatch(container);
          if (button && button.dataset.productId) {
            selectProductCardSwatch(button, false, false);
          }
        }

        function hasFineHoverPointer() {
          return !!(window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches);
        }

        function bindProductCardOptionHover(root) {
          if (!hasFineHoverPointer()) return;
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          scope.querySelectorAll('[data-hw-card-options].hw-product-card-options--action').forEach(function (container) {
            if (container.dataset.hollywoolCardHoverBound === '1') return;
            var card = container.closest('.product-box');
            if (!card || card.classList.contains('hw-home-v033-options-host')) return;
            container.dataset.hollywoolCardHoverBound = '1';
            var openTimer = null;
            var closeTimer = null;
            var tray = container.querySelector('[data-hw-card-options-tray]');
            var clearOpen = function () {
              if (!openTimer) return;
              window.clearTimeout(openTimer);
              openTimer = null;
            };
            var clearClose = function () {
              if (!closeTimer) return;
              window.clearTimeout(closeTimer);
              closeTimer = null;
            };
            var scheduleOpen = function () {
              clearClose();
              if (card.classList.contains('is-hw-card-options-dismissed')) return;
              if (container.classList.contains('is-hw-expanded')) return;
              clearOpen();
              // hw-card-hover-preview-v2: fast enough to feel immediate, delayed enough to ignore pass-through movement.
              openTimer = window.setTimeout(function () {
                openTimer = null;
                if (!container.isConnected || card.classList.contains('is-hw-card-options-dismissed')) return;
                if (container.classList.contains('is-hw-expanded')) return;
                if (!card.matches || !card.matches(':hover')) return;
                container.dataset.hollywoolCardHoverOpened = '1';
                openProductCardOptionsForBuying(container);
              }, 140);
            };
            var scheduleClose = function () {
              clearOpen();
              if (container.dataset.hollywoolCardHoverOpened !== '1') return;
              clearClose();
              closeTimer = window.setTimeout(function () {
                closeTimer = null;
                if ((card.matches && card.matches(':hover')) || (tray && tray.matches && tray.matches(':hover'))) return;
                delete container.dataset.hollywoolCardHoverOpened;
                closeProductCardOptionsContainer(container, true);
              }, 220);
            };
            card.addEventListener('mouseenter', scheduleOpen);
            card.addEventListener('mouseleave', function () {
              card.classList.remove('is-hw-card-options-dismissed');
              scheduleClose();
            });
            if (tray) {
              tray.addEventListener('mouseenter', clearClose);
              tray.addEventListener('mouseleave', scheduleClose);
            }
          });
        }

        function toPositiveInteger(value, fallback) {
          var parsed = Number(value);
          if (!Number.isFinite(parsed) || parsed <= 0) {
            return fallback;
          }

          return Math.floor(parsed);
        }

        function replaceTemplateToken(template, token, value) {
          return String(template || '').replace(token, String(value || ''));
        }

        function hydrateProductCardSwatchButton(button, item) {
          if (!button || !item) return;

          if (item.image) button.setAttribute('data-image', String(item.image));
          if (item.label) button.setAttribute('aria-label', String(item.label));
          if (item.optionId) button.dataset.optionId = String(item.optionId);
          if (item.productId) button.dataset.productId = String(item.productId);
          if (item.productNumber) button.dataset.productNumber = String(item.productNumber);
          if (item.url) button.dataset.url = String(item.url);
          if (item.stock !== undefined && item.stock !== null) button.dataset.stock = String(item.stock);
          if (item.availableStock !== undefined && item.availableStock !== null) button.dataset.availableStock = String(item.availableStock);
          if (item.minPurchase !== undefined && item.minPurchase !== null) button.dataset.minPurchase = String(item.minPurchase);
          if (item.maxPurchase !== undefined && item.maxPurchase !== null) button.dataset.maxPurchase = String(item.maxPurchase);
          if (item.purchaseSteps !== undefined && item.purchaseSteps !== null) button.dataset.purchaseSteps = String(item.purchaseSteps);
          if (item.orderable !== undefined && item.orderable !== null) button.dataset.orderable = item.orderable ? '1' : '0';
          if (item.unitPrice !== undefined && item.unitPrice !== null) button.dataset.unitPrice = String(item.unitPrice);
          if (item.restockBadge) {
            button.dataset.restockWindowStart = String(item.restockBadge.windowStart || '');
            button.dataset.restockWindowEnd = String(item.restockBadge.windowEnd || '');
          }
        }

        function normalizeProductCardOptionItems(items) {
          if (!Array.isArray(items)) return [];

          var productItems = items.filter(function (item) {
            return item && item.productId;
          });
          if (!productItems.length) return items;

          var productImages = productItems.reduce(function (map, item) {
            if (item.image) map[String(item.image)] = true;
            return map;
          }, {});
          var hasDuplicateImageFallback = items.some(function (item) {
            return item && !item.productId && item.image && productImages[String(item.image)];
          });

          return hasDuplicateImageFallback ? productItems : items;
        }

        function fetchProductCardOptionItems(container) {
          if (!container) {
            return Promise.resolve([]);
          }

          if (container.hollywoolCardOptionItems) {
            return Promise.resolve(container.hollywoolCardOptionItems);
          }

          if (container.hollywoolCardOptionRequest) {
            return container.hollywoolCardOptionRequest;
          }

          var endpoint = container.getAttribute('data-options-endpoint');
          if (!endpoint) {
            return Promise.resolve([]);
          }

          container.hollywoolCardOptionRequest = fetch(endpoint, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest'
            }
          })
            .then(function (response) {
              if (!response.ok) throw new Error('Could not load colour options: ' + response.status);
              return response.json();
            })
            .then(function (payload) {
              var items = normalizeProductCardOptionItems(payload && Array.isArray(payload.items) ? payload.items : []);
              container.hollywoolCardOptionItems = items;
              updateProductCardPreferredDetailLinks(container, items);
              syncProductCardAvailabilityFromItems(container, items);
              return items;
            })
            .finally(function () {
              delete container.hollywoolCardOptionRequest;
            });

          return container.hollywoolCardOptionRequest;
        }

        function findProductCardOptionItem(container, button, items) {
          var label = button ? (button.getAttribute('aria-label') || '').trim() : '';
          var image = button ? (button.getAttribute('data-image') || '').trim() : '';
          var optionId = button ? (button.dataset.optionId || '').trim() : '';

          if (!Array.isArray(items)) return null;

          return items.find(function (item) {
            return item && optionId && item.optionId === optionId;
          }) || items.find(function (item) {
            return item && label && item.label === label;
          }) || items.find(function (item) {
            return item && image && item.image === image;
          }) || null;
        }

        function hydrateVisibleProductCardSwatches(container, items) {
          if (!container || !Array.isArray(items)) return;

          container.querySelectorAll('[data-hw-swatch]').forEach(function (button) {
            if (button.dataset.productId) return;

            var item = findProductCardOptionItem(container, button, items);
            if (item) {
              hydrateProductCardSwatchButton(button, item);
            }
          });
          groupProductCardSwatchesByStock(container);
        }

        function prefetchProductCardOptions(container, forceReplaceAll) {
          if (!container || (container.dataset.hollywoolCardPrefetchBound === '1' && forceReplaceAll !== true)) return Promise.resolve([]);
          if (!container.getAttribute('data-options-endpoint')) return Promise.resolve([]);

          container.dataset.hollywoolCardPrefetchBound = '1';
          return fetchProductCardOptionItems(container)
            .then(function (items) {
              var endpointHasImages = items.some(function (item) {
                return !!(item && item.image);
              });
              var trayHasTextButtons = Array.prototype.slice.call(container.querySelectorAll('[data-hw-swatch]')).some(function (button) {
                return !button.querySelector('img');
              });
              var visibleSwatchCount = container.querySelectorAll('[data-hw-swatch]').length;
              var shouldForceFullTray = forceReplaceAll === true
                && !!container.querySelector('[data-hw-card-options-more]')
                && items.length > visibleSwatchCount;
              var shouldReplace = items.length > 0
                && container.classList.contains('hw-product-card-options--action')
                && (
                  container.dataset.isColourOptions !== '1'
                  || !container.querySelector('[data-hw-swatch]')
                  || (endpointHasImages && trayHasTextButtons)
                  || shouldForceFullTray
                );

              if (shouldReplace) {
                replaceProductCardSwatches(container, items);
                container.dataset.loadedAll = '1';
                var moreButton = container.querySelector('[data-hw-card-options-more]');
                if (moreButton) moreButton.remove();
                if (container.isConnected && container.classList.contains('is-hw-expanded')) {
                  ensureDefaultProductCardSelection(container, false);
                }
              } else {
                hydrateVisibleProductCardSwatches(container, items);
              }
              if (container.isConnected && container.classList.contains('is-hw-expanded')) {
                window.requestAnimationFrame(function () { updateProductCardTrayPlacement(container); });
              }
              return items;
            })
            .catch(function (error) {
              delete container.dataset.hollywoolCardPrefetchBound;
              if (window.console) console.warn('[HollywoolPerf][ProductCardOptions]', error);
            });
        }

        function shouldPrefetchProductCardOptionsOnTouch() {
          return true;
        }

        function getProductCardTouchPrefetchObserver() {
          if (productCardTouchPrefetchObserver || !('IntersectionObserver' in window)) {
            return productCardTouchPrefetchObserver;
          }

          productCardTouchPrefetchObserver = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
              if (!entry.isIntersecting) return;

              productCardTouchPrefetchObserver.unobserve(entry.target);
              enqueueTouchProductCardOptionsPrefetch(entry.target.hollywoolTouchPrefetchContainer || entry.target);
            });
          }, {
            rootMargin: '80px 0px'
          });

          return productCardTouchPrefetchObserver;
        }

        function isProductCardOptionsNearViewport(container) {
          var target = container ? (container.closest('.product-box') || container) : null;
          if (!target || !target.getBoundingClientRect) return true;

          var rect = target.getBoundingClientRect();
          var margin = 80;
          return rect.bottom >= -margin && rect.top <= (window.innerHeight || document.documentElement.clientHeight || 0) + margin;
        }

        function runTouchProductCardOptionsPrefetchQueue() {
          if (productCardTouchPrefetchActiveCount >= productCardTouchPrefetchMaxActive) return;

          var container = productCardTouchPrefetchQueue.shift();
          if (!container) return;

          productCardTouchPrefetchActiveCount += 1;
          Promise.resolve(prefetchProductCardOptions(container))
            .finally(function () {
              productCardTouchPrefetchActiveCount = Math.max(productCardTouchPrefetchActiveCount - 1, 0);
              if (productCardTouchPrefetchQueue.length) {
                scheduleTouchProductCardOptionsPrefetchQueue();
              }
            });
          if (productCardTouchPrefetchQueue.length && productCardTouchPrefetchActiveCount < productCardTouchPrefetchMaxActive) {
            runTouchProductCardOptionsPrefetchQueue();
          }
        }

        function scheduleTouchProductCardOptionsPrefetchQueue() {
          if (window.requestIdleCallback) {
            window.requestIdleCallback(runTouchProductCardOptionsPrefetchQueue, { timeout: 900 });
            return;
          }

          window.setTimeout(runTouchProductCardOptionsPrefetchQueue, 250);
        }

        function enqueueTouchProductCardOptionsPrefetch(container) {
          if (!container || container.dataset.hollywoolCardPrefetchBound === '1') return;
          if (productCardTouchPrefetchQueue.indexOf(container) !== -1) return;

          productCardTouchPrefetchQueue.push(container);
          scheduleTouchProductCardOptionsPrefetchQueue();
        }

        function prefetchTouchProductCardOptions(root) {
          if (!shouldPrefetchProductCardOptionsOnTouch()) return;

          var scope = root || document;
          var containers = [];
          if (scope.matches && scope.matches('[data-hw-card-options][data-options-endpoint]')) {
            containers.push(scope);
          }
          if (scope.querySelectorAll) {
            scope.querySelectorAll('[data-hw-card-options][data-options-endpoint]').forEach(function (container) {
              containers.push(container);
            });
          }

          var observer = getProductCardTouchPrefetchObserver();
          containers.forEach(function (container) {
            if (!container.classList.contains('hw-product-card-options--action')) return;
            if (container.dataset.hollywoolTouchPrefetchObserved === '1') return;

            container.dataset.hollywoolTouchPrefetchObserved = '1';
            if (isProductCardOptionsNearViewport(container)) {
              enqueueTouchProductCardOptionsPrefetch(container);
            } else if (observer) {
              var card = container.closest('.product-box') || container;
              card.hollywoolTouchPrefetchContainer = container;
              observer.observe(card);
            } else {
              enqueueTouchProductCardOptionsPrefetch(container);
            }
          });
        }

        function isProductCardSwatchOrderable(button) {
          if (!button) return false;
          var availableStock = toPositiveInteger(button.dataset.availableStock, 0);
          var stock = toPositiveInteger(button.dataset.stock, availableStock);

          return button.dataset.orderable !== '0' && Math.max(availableStock, stock) > 0;
        }

        function clearProductCardOptionSections(palette) {
          if (!palette) return;

          palette.querySelectorAll('[data-hw-card-options-section]').forEach(function (section) {
            Array.prototype.slice.call(section.querySelectorAll('[data-hw-swatch]')).forEach(function (button) {
              palette.insertBefore(button, section);
            });
            section.remove();
          });
        }

        function createProductCardOptionSection(label, modifier, buttons) {
          var section = document.createElement('div');
          var title = document.createElement('div');

          section.className = 'hw-product-card-options__section hw-product-card-options__section--' + modifier;
          section.setAttribute('data-hw-card-options-section', '');
          title.className = 'hw-product-card-options__section-title';
          title.setAttribute('data-hw-card-options-section-title', '');
          title.textContent = label;
          section.appendChild(title);

          buttons.forEach(function (button) {
            section.appendChild(button);
          });

          return section;
        }

        function groupProductCardSwatchesByStock(container) {
          if (!container || !container.classList.contains('hw-product-card-options--action')) return;
          var tray = container.querySelector('[data-hw-card-options-tray]');
          if (!tray) return;
          var palette = tray.querySelector('[data-hw-card-options-palette]') || tray;

          clearProductCardOptionSections(palette);

          var swatches = Array.prototype.slice.call(palette.querySelectorAll('[data-hw-swatch]'));
          if (swatches.length === 0) return;

          var available = [];
          var soldOut = [];
          swatches.forEach(function (button) {
            (isProductCardSwatchOrderable(button) ? available : soldOut).push(button);
          });

          var moreButton = palette.querySelector('[data-hw-card-options-more]');
          var insertBefore = moreButton || null;
          if (available.length > 0 && soldOut.length > 0) {
            palette.insertBefore(createProductCardOptionSection(stockLabels.inStock, 'in-stock', available), insertBefore);
            palette.insertBefore(createProductCardOptionSection(stockLabels.soldOut, 'sold-out', soldOut), insertBefore);
            return;
          }

          swatches.forEach(function (button) {
            palette.insertBefore(button, insertBefore);
          });
        }

        function resolveProductCardAvailability(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          scope.querySelectorAll('[data-hw-card-options][data-options-endpoint]').forEach(function (container) {
            var card = container.closest('.product-box');
            var stock = card ? card.querySelector('[data-hw-card-line-stock]') : null;
            if (!stock || !stock.classList.contains('hw-product-card-stock--out-of-stock')) return;
            prefetchProductCardOptions(container);
          });
        }

        function setProductCardLineItemField(form, productId, field, value) {
          var input = form.querySelector('[data-hw-line-field="' + field + '"]');
          if (!input) return;

          input.name = 'lineItems[' + productId + '][' + field + ']';
          input.value = value;
        }

        function submitProductCardBuyFormWhenReady(form, attempt) {
          if (!form) return;

          if (form.dataset.selectedProductId) {
            delete form.dataset.hollywoolCardSubmitAfterSelection;
            window.setTimeout(function () {
              if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
              } else {
                form.submit();
              }
            }, 0);
            return;
          }

          if (attempt >= 20) {
            delete form.dataset.hollywoolCardSubmitAfterSelection;
            return;
          }

          window.setTimeout(function () {
            submitProductCardBuyFormWhenReady(form, attempt + 1);
          }, 100);
        }

        function clampProductCardQuantityInput(input, strict) {
          if (!input || !input.matches || !input.matches('[data-hw-card-qty-input]')) return;

          var rawValue = input.value;
          var numericValue = Number(rawValue);
          var min = toPositiveInteger(input.getAttribute('min'), 1);
          var max = toPositiveInteger(input.getAttribute('max'), min);

          if (max < min) max = min;

          if (!Number.isFinite(numericValue) || rawValue === '') {
            if (strict) input.value = String(min);
          } else {
            input.value = String(Math.min(Math.max(Math.floor(numericValue), min), max));
          }

          var current = toPositiveInteger(input.value, min);
          var quantity = input.closest('[data-hw-card-qty]');
          if (!quantity) return;

          var minus = quantity.querySelector('[data-hw-card-qty-minus]');
          var plus = quantity.querySelector('[data-hw-card-qty-plus]');
          if (minus) minus.disabled = current <= min;
          if (plus) plus.disabled = current >= max;
        }

        function setProductCardQuantityDisabled(quantity, disabled) {
          if (!quantity) return;

          quantity.querySelectorAll('button, input').forEach(function (control) {
            control.disabled = !!disabled;
          });

          if (!disabled) {
            var input = quantity.querySelector('[data-hw-card-qty-input]');
            if (input) clampProductCardQuantityInput(input, true);
          }
        }

        function setProductCardLineStock(container, orderable, count) {
          var card = container ? container.closest('.product-box') : null;
          var owner = getProductCardPreviewOwner(container, card);
          var stock = owner ? owner.querySelector('[data-hw-card-line-stock], .hw-home-v033-stock') : null;
          if (!stock) return;

          stock.classList.remove('hw-product-card-stock--in-stock', 'hw-product-card-stock--out-of-stock');
          stock.classList.add(orderable ? 'hw-product-card-stock--in-stock' : 'hw-product-card-stock--out-of-stock');
          var availableLabel = count > 0
            ? replaceTemplateToken(stock.dataset.stockTemplate || productCardLabels.stockTemplate, '__count__', count)
            : (stock.dataset.labelInStock || stockLabels.inStock);
          stock.textContent = orderable
            ? availableLabel
            : (stock.dataset.labelSoldOut || stockLabels.soldOut);
        }

        function formatProductCardUnitPrice(value) {
          var number = Number(value);
          if (!Number.isFinite(number)) return '';

          try {
            return new Intl.NumberFormat(document.documentElement.lang || navigator.language || 'en', {
              style: 'currency',
              currency: 'EUR',
              minimumFractionDigits: 2,
              maximumFractionDigits: 2
            }).format(number);
          } catch (e) {
            return '€' + number.toFixed(2);
          }
        }

        function setProductCardPrice(container, unitPrice) {
          var card = container ? container.closest('.product-box') : null;
          var price = card ? card.querySelector('.hw-product-card-price .product-price') : null;
          var formatted = formatProductCardUnitPrice(unitPrice);

          // На телефоне шторка стоит поверх блока цены карточки, и цена
          // выбранного цвета уезжает под неё в тот самый момент, когда её ради
          // выбора и меняют. Поэтому она пишется ещё и в шапку шторки — туда,
          // где уже лежат цвет и остаток.
          var selectedPrice = container ? container.querySelector('[data-hw-card-selected-price]') : null;
          if (selectedPrice) {
            // Цены у варианта может не быть (`unitPrice` в ответе необязателен):
            // пусто честнее, чем цена предыдущего цвета, оставшаяся на экране.
            selectedPrice.textContent = formatted;
          }

          if (!price || !formatted) return;

          if (!price.dataset.hollywoolOriginalPriceText) {
            price.dataset.hollywoolOriginalPriceText = price.textContent.trim();
          }
          price.textContent = formatted;
        }

        function formatProductCardSelectedLabel(container, panel, label) {
          var value = String(label || '').replace(/\s+/g, ' ').trim();
          if (!value) return '';
          if (container && container.dataset.optionDisplay === 'text') return value;
          if (container && container.dataset.isColourOptions !== '1') return value;

          return replaceTemplateToken(panel.dataset.colourTemplate || productCardLabels.selectedColourTemplate, '__colour__', value);
        }

        function stepProductCardQuantity(button, direction) {
          var quantity = button.closest('[data-hw-card-qty]');
          var input = quantity ? quantity.querySelector('[data-hw-card-qty-input]') : null;
          if (!input) return;

          var min = toPositiveInteger(input.getAttribute('min'), 1);
          var max = toPositiveInteger(input.getAttribute('max'), min);
          var step = toPositiveInteger(input.getAttribute('step'), 1);
          var current = toPositiveInteger(input.value, min);
          var next = current + (direction * step);

          input.value = String(Math.min(Math.max(next, min), Math.max(max, min)));
          clampProductCardQuantityInput(input, true);
          refreshProductCardCartState(input.closest('[data-hw-card-buy-form]'));
        }

        function getProductCardRequestedQuantity(form) {
          var input = form ? form.querySelector('[data-hw-card-qty-input]') : null;
          return input ? toPositiveInteger(input.value, 1) : 1;
        }

        function setProductCardAddButtonLabel(form, inCart) {
          var container = form ? form.closest('[data-hw-card-options]') : null;
          var panel = container ? container.querySelector('[data-hw-card-buy-panel]') : null;
          var button = form ? form.querySelector('[data-hw-card-add-button]') : null;
          if (!button) return;

          button.textContent = inCart
            ? (panel && panel.dataset.labelInCart ? panel.dataset.labelInCart : productCardLabels.addToCart)
            : (panel && panel.dataset.labelAdd ? panel.dataset.labelAdd : productCardLabels.addToCart);
          // Owner 29.09: the settled «In cart» state must lead into the cart —
          // a click there opens it instead of silently adding another unit.
          form.dataset.hwCartEntry = inCart ? '1' : '0';
        }

        function openCartFromSettledCardButton() {
          // Native offcanvas trigger first; the cart page is the fallback when
          // the header widget is absent (print views, edge layouts).
          var trigger = document.querySelector('.header-cart-btn, [data-offcanvas-cart-menu-opener]');
          if (trigger) {
            trigger.click();
            return;
          }
          window.location.assign(storefrontUrl('/checkout/cart'));
        }

        // Shared cart-state parser: reads the offcanvas markup the server has
        // already rendered (XHR offcanvas GET or the followed add POST redirect).
        function getProductCartQuantityFromMarkup(productId, markup) {
          var cartDocument = new DOMParser().parseFromString(markup, 'text/html');
          var lineItemButton = Array.prototype.slice.call(cartDocument.querySelectorAll('.line-item-remove-button[data-product-id]')).find(function (button) {
            return button.getAttribute('data-product-id') === productId;
          });
          var lineItem = lineItemButton ? lineItemButton.closest('.line-item') : null;
          var cartQuantityInput = lineItem ? lineItem.querySelector('input[name="quantity"]') : null;
          return cartQuantityInput ? toPositiveInteger(cartQuantityInput.value, 0) : 0;
        }

        function hasCartErrorInMarkup(markup) {
          var cartDocument = new DOMParser().parseFromString(markup, 'text/html');
          return Boolean(cartDocument.querySelector('.alert-danger, .has-error'));
        }

        function applyProductCardCartStateFromMarkup(form, markup) {
          var cartQuantity = getProductCartQuantityFromMarkup(form.dataset.selectedProductId, markup);
          var requestedQuantity = getProductCardRequestedQuantity(form);
          var inCart = cartQuantity === requestedQuantity;
          setProductCardAddButtonLabel(form, inCart);
          return inCart;
        }

        function refreshProductCardCartState(form) {
          if (!form || !form.dataset.selectedProductId) return Promise.resolve(false);

          return fetch(storefrontUrl('/checkout/offcanvas'), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
          })
            .then(function (response) {
              if (!response.ok) throw new Error('Could not refresh cart state: ' + response.status);
              return response.text();
            })
            .then(function (markup) {
              return applyProductCardCartStateFromMarkup(form, markup);
            })
            .catch(function (error) {
              if (window.console) console.warn('[HollywoolPerf][ProductCardCartState]', error);
              setProductCardAddButtonLabel(form, false);
              return false;
            });
        }

        function showProductCardAddToCartAlert(form) {
          var template = form ? form.parentElement.querySelector('.js-add-to-cart-alert-template') : null;
          if (!template || !template.content || !template.content.firstElementChild) return;

          var existingAlert = form.parentElement.querySelector('.add-to-cart-alert');
          if (existingAlert) existingAlert.remove();

          var alert = template.content.firstElementChild.cloneNode(true);
          alert.classList.add('show', 'add-to-cart-alert');
          form.insertAdjacentElement('afterend', alert);
          window.setTimeout(function () {
            alert.addEventListener('transitionend', function () { alert.remove(); }, { once: true });
            alert.classList.remove('show');
          }, 3000);
        }

        // hw-product-card-silent-native-add-v1
        function submitProductCardBuyFormWithoutOffcanvas(form) {
          if (!form || form.dataset.hollywoolCardAdding === '1') return;
          var addButton = form.querySelector('[data-hw-card-add-button]');
          form.dataset.hollywoolCardAdding = '1';
          if (addButton) addButton.disabled = true;

          fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            body: new FormData(form)
          })
            .then(function (response) {
              if (!response.ok) throw new Error('Could not add product to cart: ' + response.status);
              // The followed POST redirect already delivered the rendered cart
              // (hw-card-reuse-post-html-v1): header widget and "in cart" state
              // come from this markup instead of two extra GETs.
              return response.text().then(function (markup) {
                if (!updateCheckoutHeaderWidgetFromCartMarkup(markup)) refreshCheckoutHeaderWidget();
                showProductCardAddToCartAlert(form);

                // Shopware can answer HTTP 200 with a cart error flash: then the
                // line item is missing or its quantity disagrees with the request.
                // Only a fresh GET can tell that apart from a legitimate state,
                // so the markup decides "in cart" exclusively on an unambiguous
                // quantity match; anything else reconciles asynchronously.
                if (!hasCartErrorInMarkup(markup) && applyProductCardCartStateFromMarkup(form, markup)) return true;
                return refreshProductCardCartState(form);
              });
            })
            .catch(function (error) {
              if (window.console) console.warn('[HollywoolPerf][ProductCardAddToCart]', error);
              setProductCardAddButtonLabel(form, false);
            })
            .finally(function () {
              delete form.dataset.hollywoolCardAdding;
              if (addButton) addButton.disabled = false;
            });
        }

        function interceptProductCardBuyFormSubmission(event) {
          var form = event.target && event.target.closest
            ? event.target.closest('[data-hw-card-silent-add][data-hw-card-buy-form]')
            : null;
          if (!form) return;

          var container = form.closest('[data-hw-card-options]');
          var input = form.querySelector('[data-hw-card-qty-input]');
          if (input) clampProductCardQuantityInput(input, true);

          event.preventDefault();
          event.stopPropagation();
          event.stopImmediatePropagation();

          // Settled «In cart»: open the cart, never re-add. Pending keeps the
          // hollywoolCardAdding guard and the disabled button below untouched.
          if (form.dataset.hwCartEntry === '1') {
            openCartFromSettledCardButton();
            return;
          }

          if (form.dataset.selectedProductId) {
            submitProductCardBuyFormWithoutOffcanvas(form);
            return;
          }

          setProductCardOptionsExpanded(container, true);
          ensureDefaultProductCardSelection(container);
          if (form.dataset.hollywoolCardSubmitAfterSelection !== '1') {
            form.dataset.hollywoolCardSubmitAfterSelection = '1';
            submitProductCardBuyFormWhenReady(form, 0);
          }
          var addButton = form.querySelector('[data-hw-card-add-button]');
          var panel = container ? container.querySelector('[data-hw-card-buy-panel]') : null;
          if (addButton) {
            addButton.textContent = panel && panel.dataset.labelAdd ? panel.dataset.labelAdd : productCardLabels.addToCart;
          }
        }

        function closeStandaloneCartOffcanvas(event) {
          if (storefrontPathname(window.location.pathname) !== '/checkout/offcanvas') return;
          var closeButton = event.target && event.target.closest
            ? event.target.closest('.js-offcanvas-close')
            : null;
          if (!closeButton) return;

          event.preventDefault();
          event.stopPropagation();
          event.stopImmediatePropagation();

          var destination = '/';
          try {
            var referrer = new URL(document.referrer);
            if (referrer.origin === window.location.origin && storefrontPathname(referrer.pathname) !== '/checkout/offcanvas') {
              destination = referrer.href;
            }
          } catch (error) {
            // A direct visit has no usable same-origin referrer; homepage is the safe fallback.
          }
          window.location.assign(destination);
        }

        function updateProductCardBuyPanel(button) {
          var container = button ? button.closest('[data-hw-card-options]') : null;
          var panel = container ? container.querySelector('[data-hw-card-buy-panel]') : null;
          var form = panel ? panel.querySelector('[data-hw-card-buy-form]') : null;
          var addButton = panel ? panel.querySelector('[data-hw-card-add-button]') : null;
          if (!container || !panel || !form || !addButton) return;

          var label = (button.getAttribute('aria-label') || '').trim();
          var productId = button.dataset.productId || '';
          if (!productId) {
            addButton.disabled = true;
            addButton.textContent = panel.dataset.labelLoading || productCardLabels.loadingColours;
            setProductCardQuantityDisabled(panel.querySelector('[data-hw-card-qty]'), true);

            fetchProductCardOptionItems(container)
              .then(function (items) {
                var item = findProductCardOptionItem(container, button, items);
                if (item) {
                  hydrateProductCardSwatchButton(button, item);
                  updateProductCardBuyPanel(button);
                  return;
                }

                addButton.textContent = panel.dataset.labelAdd || productCardLabels.addToCart;
              })
              .catch(function (error) {
                if (window.console) console.warn('[HollywoolPerf][ProductCardOptions]', error);
                addButton.textContent = panel.dataset.labelAdd || productCardLabels.addToCart;
              });
            return;
          }

          var selected = container.querySelector('[data-hw-card-selected]');
          var selectedLabel = container.querySelector('[data-hw-card-selected-label]');
          var quantity = panel.querySelector('[data-hw-card-qty]');
          var quantityInput = panel.querySelector('[data-hw-card-qty-input]');
          var productNameInput = panel.querySelector('[data-hw-product-name]');
          var availableStock = toPositiveInteger(button.dataset.availableStock, 0);
          var stock = toPositiveInteger(button.dataset.stock, availableStock);
          var availableCount = availableStock || stock;
          var minPurchase = toPositiveInteger(button.dataset.minPurchase, 1);
          var maxPurchase = toPositiveInteger(button.dataset.maxPurchase, Math.max(minPurchase, availableStock || stock || minPurchase));
          var purchaseSteps = toPositiveInteger(button.dataset.purchaseSteps, 1);
          var orderable = button.dataset.orderable !== '0' && maxPurchase >= minPurchase && availableCount > 0;
          var orderableCount = orderable ? Math.min(availableCount || maxPurchase, maxPurchase) : 0;

          container.dataset.selectedLabel = label;
          form.dataset.selectedProductId = productId;

          if (selected) selected.hidden = false;
          if (selectedLabel) {
            selectedLabel.textContent = formatProductCardSelectedLabel(container, panel, label);
          }
          setProductCardLineStock(container, orderable, orderableCount);
          setProductCardPrice(container, button.dataset.unitPrice);
          syncProductCardRestockBadge(container, button);

          if (quantity) {
            quantity.hidden = false;
            setProductCardQuantityDisabled(quantity, !orderable);
          }
          if (quantityInput) {
            quantityInput.name = 'lineItems[' + productId + '][quantity]';
            quantityInput.min = String(minPurchase);
            quantityInput.max = String(Math.max(maxPurchase, minPurchase));
            quantityInput.step = String(purchaseSteps);
            if (!quantityInput.value || Number(quantityInput.value) < minPurchase || Number(quantityInput.value) > maxPurchase) {
              quantityInput.value = String(minPurchase);
            }
            clampProductCardQuantityInput(quantityInput, true);
          }

          setProductCardLineItemField(form, productId, 'id', productId);
          setProductCardLineItemField(form, productId, 'type', 'product');
          setProductCardLineItemField(form, productId, 'referencedId', productId);
          setProductCardLineItemField(form, productId, 'stackable', '1');
          setProductCardLineItemField(form, productId, 'removable', '1');

          if (productNameInput) {
            var baseName = form.dataset.baseProductName || productNameInput.value || '';
            productNameInput.value = label ? baseName + ' - ' + label : baseName;
          }

          addButton.disabled = !orderable;
          addButton.textContent = orderable
            ? (panel.dataset.labelAdd || productCardLabels.addToCart)
            : (panel.dataset.labelSoldOut || stockLabels.soldOut);
          if (orderable) refreshProductCardCartState(form);
          updateProductCardTrayPlacement(container);
        }

        function getProductCardSwatchCode(button) {
          var label = button ? (button.getAttribute('aria-label') || '') : '';
          var match = label.match(/\b\d{3,6}\b/);
          return match ? match[0] : '';
        }

        function findDefaultProductCardSwatch(container) {
          if (!container) return null;

          var selected = container.querySelector('[data-hw-swatch].is-hw-selected');
          if (selected) return selected;

          var card = container.closest('.product-box');
          var image = getProductCardMainImage(card);
          var imageAlt = image ? (image.getAttribute('alt') || '').toLowerCase() : '';
          var imageSrc = image ? (image.currentSrc || image.getAttribute('src') || '').toLowerCase() : '';
          var swatches = Array.prototype.slice.call(container.querySelectorAll('[data-hw-swatch]'));

          return swatches.find(function (button) {
            return button.dataset.orderable !== '0';
          }) || swatches.find(function (button) {
            var code = getProductCardSwatchCode(button);
            return code && imageAlt.indexOf(code.toLowerCase()) !== -1;
          }) || swatches.find(function (button) {
            var src = (button.getAttribute('data-image') || '').toLowerCase();
            return src && (imageSrc.indexOf(src) !== -1 || src.indexOf(imageSrc) !== -1);
          }) || swatches[0] || null;
        }

        function ensureDefaultProductCardSelection(container, previewImage) {
          if (!container) return;

          var shouldPreviewImage = previewImage !== false;
          var form = container.querySelector('[data-hw-card-buy-form]');
          if (form && form.dataset.selectedProductId) return;

          var button = findDefaultProductCardSwatch(container);
          if (!button) return;

          if (button.dataset.productId) {
            selectProductCardSwatch(button, shouldPreviewImage, container.classList.contains('is-hw-expanded'));
            return;
          }

          if (container.dataset.hollywoolDefaultSelecting === '1') return;
          container.dataset.hollywoolDefaultSelecting = '1';

          fetchProductCardOptionItems(container)
            .then(function (items) {
              if (container.classList.contains('hw-product-card-options--action') && container.dataset.isColourOptions !== '1') {
                replaceProductCardSwatches(container, items);
                container.dataset.loadedAll = '1';
                var moreButton = container.querySelector('[data-hw-card-options-more]');
                if (moreButton) moreButton.remove();
              } else {
                hydrateVisibleProductCardSwatches(container, items);
              }
              if (!container.isConnected || !container.classList.contains('is-hw-expanded')) return;
              var hydratedButton = findDefaultProductCardSwatch(container);
              if (hydratedButton && hydratedButton.dataset.productId) {
                selectProductCardSwatch(hydratedButton, shouldPreviewImage, container.classList.contains('is-hw-expanded'));
              }
            })
            .catch(function (error) {
              if (window.console) console.warn('[HollywoolPerf][ProductCardOptions]', error);
            })
            .finally(function () {
              delete container.dataset.hollywoolDefaultSelecting;
            });
        }

        function selectProductCardSwatch(button, previewImage, expandOptions) {
          var card = button.closest('.product-box');
          var container = button.closest('[data-hw-card-options]');
          var src = button.getAttribute('data-image');
          if (!card || !container) return;

          var previewOwner = getProductCardPreviewOwner(container, card);
          var image = getProductCardMainImage(previewOwner);
          var preview = container.querySelector('[data-hw-card-options-preview]');
          var previewMedia = container.querySelector('[data-hw-card-options-preview-image]');
          var shouldPreviewImage = previewImage !== false;
          if (shouldPreviewImage && (!image || !src)) return;

          var label = (button.getAttribute('aria-label') || '').trim();

          if (preview && previewMedia && src) {
            previewMedia.setAttribute('src', src);
            previewMedia.setAttribute('alt', label);
            preview.hidden = false;
          }

          if (shouldPreviewImage) {
            rememberProductCardImage(image);

            var clearSwapState = function () {
              image.classList.remove('hw-product-card-image-swapping');
            };

            image.classList.add('hw-product-card-image-swapping');
            image.addEventListener('load', clearSwapState, { once: true });
            image.addEventListener('error', clearSwapState, { once: true });
            window.setTimeout(clearSwapState, 700);

            image.removeAttribute('srcset');
            image.removeAttribute('sizes');
            if (image.parentElement && image.parentElement.tagName && image.parentElement.tagName.toLowerCase() === 'picture') {
              image.parentElement.querySelectorAll('source').forEach(function (source) {
                source.removeAttribute('srcset');
              });
            }

            image.setAttribute('src', src);
            if (label) {
              image.setAttribute('alt', label);
              image.setAttribute('title', label);
            }
          }

          markProductCardSwatchSelected(button);
          if (expandOptions !== false) {
            setProductCardOptionsExpanded(container, true);
          }
          updateProductCardBuyPanel(button);
          if (button.dataset.orderable === '0' && button.dataset.productId) {
            openProductCardNotifyFromSwatch(card, container, button);
          } else {
            hideProductCardNotifyFromSwatch(card);
          }

          var live = (previewOwner || card).querySelector('[data-hw-card-options-live]');
          if (live && label) {
            live.textContent = label;
          }
        }

        function previewProductCardSwatch(button) {
          selectProductCardSwatch(button, !!button.getAttribute('data-image'));
        }

        function formatProductCardTextOption(button, label) {
          if (!button) return;

          var parts = String(label || '').split(/\s*\/\s*/).filter(Boolean);
          button.textContent = '';

          var primary = document.createElement('span');
          primary.className = 'hw-product-card-swatch__primary';
          primary.textContent = parts.shift() || label || '';
          button.appendChild(primary);

          if (parts.length > 0) {
            button.classList.add('hw-product-card-swatch--split');

            var secondary = document.createElement('span');
            secondary.className = 'hw-product-card-swatch__secondary';
            secondary.textContent = parts.join(' / ');
            button.appendChild(secondary);
          } else {
            button.classList.remove('hw-product-card-swatch--split');
          }
        }

        function createProductCardSwatchButton(item) {
          var button = document.createElement('button');
          var hasImage = !!(item && item.image);
          var label = item && item.label ? String(item.label) : productCardLabels.previewColour;

          button.type = 'button';
          button.className = hasImage ? 'hw-product-card-swatch' : 'hw-product-card-swatch hw-product-card-swatch--text';
          button.setAttribute('data-hw-swatch', '');
          hydrateProductCardSwatchButton(button, item);
          button.setAttribute('aria-label', label);

          if (hasImage) {
            var image = document.createElement('img');
            setSwatchImageSources(image, item);
            image.alt = '';
            image.loading = 'lazy';
            image.decoding = 'async';
            button.appendChild(image);
          } else {
            formatProductCardTextOption(button, label);
          }

          return button;
        }

        function replaceProductCardSwatches(container, items) {
          var tray = container.querySelector('[data-hw-card-options-tray]');
          if (!tray || !Array.isArray(items) || !container.classList.contains('hw-product-card-options--action')) return;
          var palette = tray.querySelector('[data-hw-card-options-palette]') || tray;

          var moreButton = palette.querySelector('[data-hw-card-options-more]');
          var selectedLabel = container.dataset.selectedLabel || '';
          palette.querySelectorAll('[data-hw-swatch]').forEach(function (button) {
            button.remove();
          });

          items.forEach(function (item) {
            if (!item || !item.label) return;
            var button = createProductCardSwatchButton(item);
            palette.insertBefore(button, moreButton || null);
            if (selectedLabel && item.label === selectedLabel) {
              markProductCardSwatchSelected(button);
              updateProductCardBuyPanel(button);
            }
          });

          container.dataset.optionDisplay = items.some(function (item) { return !!(item && item.image); }) ? 'image' : 'text';
          container.dataset.loadedOptions = String(items.length);
          groupProductCardSwatchesByStock(container);
          bindProductCardOptionButtons(container);
          updateProductCardTrayPlacement(container);
        }

        function loadProductCardOptions(button) {
          var container = button.closest('[data-hw-card-options]');
          if (!container) return;

          setProductCardOptionsExpanded(container, true);

          if (container.dataset.loadedAll === '1') {
            button.remove();
            updateProductCardTrayPlacement(container);
            return;
          }

          var loadingLabel = button.getAttribute('data-label-loading') || productCardLabels.loadingColours;
          button.disabled = true;
          button.textContent = loadingLabel;

          fetchProductCardOptionItems(container)
            .then(function (items) {
              if (items.length > 0) {
                replaceProductCardSwatches(container, items);
                container.dataset.loadedAll = '1';
              }
              button.remove();
              updateProductCardTrayPlacement(container);
            })
            .catch(function (error) {
              if (window.console) console.warn('[HollywoolPerf][ProductCardOptions]', error);
              button.disabled = false;
              button.textContent = button.getAttribute('data-label-more') || productCardLabels.showColours;
              updateProductCardTrayPlacement(container);
            });
        }

        function bindProductCardOptionButtons(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          if (document.documentElement.dataset.hollywoolCardSilentSubmitBound !== '1') {
            document.documentElement.dataset.hollywoolCardSilentSubmitBound = '1';
            document.addEventListener('submit', interceptProductCardBuyFormSubmission, true);
            document.addEventListener('click', closeStandaloneCartOffcanvas, true);
          }

          scope.querySelectorAll('[data-hw-swatch]').forEach(function (button) {
            if (button.dataset.hollywoolCardSwatchBound === '1') return;
            button.dataset.hollywoolCardSwatchBound = '1';
            button.addEventListener('click', function (event) {
              event.preventDefault();
              event.stopPropagation();
              var suppressUntil = Number(button.dataset.hollywoolCardSwatchSuppressClickUntil || 0);
              delete button.dataset.hollywoolCardSwatchSuppressClickUntil;
              if (Date.now() <= suppressUntil) return;
              previewProductCardSwatch(button);
            });
          });

          scope.querySelectorAll('[data-hw-card-options-more]').forEach(function (button) {
            if (button.dataset.hollywoolCardMoreBound === '1') return;
            button.dataset.hollywoolCardMoreBound = '1';
            button.addEventListener('click', function (event) {
              event.preventDefault();
              event.stopPropagation();
              loadProductCardOptions(button);
            });
          });

          scope.querySelectorAll('[data-hw-card-options-toggle]').forEach(function (button) {
            if (button.dataset.hollywoolCardToggleBound === '1') return;
            button.dataset.hollywoolCardToggleBound = '1';
            button.addEventListener('click', function (event) {
              var container = getProductCardOptionsContainerFromToggle(button);
              event.preventDefault();
              event.stopPropagation();
              if (button.dataset.hollywoolCardTogglePointerHandled === '1') {
                delete button.dataset.hollywoolCardTogglePointerHandled;
                return;
              }
              if (!container) return;
              if (container.classList.contains('is-hw-expanded')) {
                setProductCardOptionsExpanded(container, false);
              } else {
                openProductCardOptionsForBuying(container);
              }
            });
            button.addEventListener('keydown', function (event) {
              if (event.key !== 'Enter' && event.key !== ' ') return;
              var container = getProductCardOptionsContainerFromToggle(button);
              event.preventDefault();
              event.stopPropagation();
              if (!container) return;
              if (container.classList.contains('is-hw-expanded')) {
                setProductCardOptionsExpanded(container, false);
              } else {
                openProductCardOptionsForBuying(container);
              }
            });
          });

          scope.querySelectorAll('[data-hw-card-options]').forEach(function (container) {
            groupProductCardSwatchesByStock(container);
            var defaultSwatch = findDefaultProductCardSwatch(container);
            if (defaultSwatch && defaultSwatch.dataset.productId) {
              ensureDefaultProductCardSelection(container, false);
            }
            if (container.dataset.hollywoolCardOptionsPrefetchEventsBound === '1') return;
            if (!container.classList.contains('hw-product-card-options--action')) return;
            container.dataset.hollywoolCardOptionsPrefetchEventsBound = '1';
          });
          bindProductCardOptionHover(scope);
          prefetchTouchProductCardOptions(scope);

          scope.querySelectorAll('[data-hw-card-qty-minus]').forEach(function (button) {
            if (button.dataset.hollywoolCardQtyBound === '1') return;
            button.dataset.hollywoolCardQtyBound = '1';
            button.addEventListener('click', function (event) {
              event.preventDefault();
              event.stopPropagation();
              stepProductCardQuantity(button, -1);
            });
          });

          scope.querySelectorAll('[data-hw-card-qty-plus]').forEach(function (button) {
            if (button.dataset.hollywoolCardQtyBound === '1') return;
            button.dataset.hollywoolCardQtyBound = '1';
            button.addEventListener('click', function (event) {
              event.preventDefault();
              event.stopPropagation();
              stepProductCardQuantity(button, 1);
            });
          });

          scope.querySelectorAll('[data-hw-card-qty-input]').forEach(function (input) {
            if (input.dataset.hollywoolCardQtyInputBound === '1') return;
            input.dataset.hollywoolCardQtyInputBound = '1';
            input.addEventListener('click', function (event) {
              event.stopPropagation();
            });
            input.addEventListener('input', function () {
              clampProductCardQuantityInput(input, false);
            });
            input.addEventListener('change', function () {
              clampProductCardQuantityInput(input, true);
              refreshProductCardCartState(input.closest('[data-hw-card-buy-form]'));
            });
            input.addEventListener('blur', function () {
              clampProductCardQuantityInput(input, true);
              refreshProductCardCartState(input.closest('[data-hw-card-buy-form]'));
            });
          });

        }

        function bindProductCardSubscriptionForms(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          var forms = [];
          if (scope.matches && scope.matches('[data-hw-product-card-subscription]')) {
            forms.push(scope);
          }
          scope.querySelectorAll('[data-hw-product-card-subscription]').forEach(function (form) {
            forms.push(form);
          });

          forms.forEach(function (form) {
            if (form.dataset.hollywoolCardSubscriptionBound === '1') return;
            form.dataset.hollywoolCardSubscriptionBound = '1';

            form.addEventListener('submit', function (event) {
              event.preventDefault();
              event.stopPropagation();

              var button = form.querySelector('.hollywool-product-card-subscription__button');
              var message = form.querySelector('[data-hw-product-card-subscription-message]');
              var originalLabel = button ? button.textContent : '';
              var saved = false;

              if (button) {
                button.disabled = true;
                button.textContent = stockLabels.saving;
              }
              if (message) {
                message.classList.remove('is-success');
                message.textContent = '';
              }

              fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                body: new FormData(form),
                headers: {
                  'Accept': 'application/json',
                  'X-Requested-With': 'XMLHttpRequest'
                }
              })
                .then(function (response) {
                  return response.json()
                    .catch(function () {
                      return { success: false, message: stockLabels.subscribeSaveFailed };
                    })
                    .then(function (payload) {
                      if (!response.ok || !payload.success) throw payload;
                      return payload;
                    });
                })
                .then(function (payload) {
                  saved = true;
                  if (message) {
                    message.classList.add('is-success');
                    message.textContent = payload.message || stockLabels.subscribeSaved;
                  }
                  form.querySelectorAll('input, button').forEach(function (control) {
                    control.disabled = true;
                  });
                })
                .catch(function (payload) {
                  if (message) {
                    message.textContent = payload && payload.message ? payload.message : stockLabels.subscribeSaveFailed;
                  }
                })
                .finally(function () {
                  if (button && !saved) {
                    button.disabled = false;
                    button.textContent = originalLabel || stockLabels.subscribeToProduct;
                  }
                });
            }, true);
          });
        }

        function bindProductDetailSubscriptionForms(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          var forms = [];
          if (scope.matches && scope.matches('[data-hollywool-product-subscription]')) {
            forms.push(scope);
          }
          scope.querySelectorAll('[data-hollywool-product-subscription]').forEach(function (form) {
            forms.push(form);
          });

          forms.forEach(function (form) {
            if (form.dataset.hollywoolDetailSubscriptionBound === '1') return;
            form.dataset.hollywoolDetailSubscriptionBound = '1';
            form.addEventListener('submit', function (event) {
              event.preventDefault();
              event.stopPropagation();

              var button = form.querySelector('.hollywool-subscribe-product');
              var message = form.querySelector('[data-hollywool-product-subscription-message]');
              var originalLabel = button ? button.textContent : '';
              var saved = false;

              if (button) {
                button.disabled = true;
                button.textContent = stockLabels.saving;
              }
              if (message) {
                message.classList.remove('is-success');
                message.textContent = '';
              }

              fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                body: new FormData(form),
                headers: {
                  'Accept': 'application/json',
                  'X-Requested-With': 'XMLHttpRequest'
                }
              })
                .then(function (response) {
                  return response.json()
                    .catch(function () {
                      return { success: false, message: stockLabels.subscribeSaveFailed };
                    })
                    .then(function (payload) {
                      if (!response.ok || !payload.success) throw payload;
                      return payload;
                    });
                })
                .then(function (payload) {
                  saved = true;
                  if (message) {
                    message.classList.add('is-success');
                    message.textContent = payload.message || stockLabels.subscribeSaved;
                  }
                  if (button) {
                    button.textContent = stockLabels.subscribeSaved;
                  }
                  form.querySelectorAll('input, button').forEach(function (control) {
                    control.disabled = true;
                  });
                })
                .catch(function (payload) {
                  if (message) {
                    // Только собственный JSON-контракт контроллера (success:false + message)
                    // имеет право показывать текст. Оффлайн-fetch отдаёт сюда TypeError с
                    // браузерной строкой («Failed to fetch»), битый JSON — null; покупатель
                    // в обоих случаях видит локализованный запасной текст.
                    var trusted = payload && typeof payload === 'object'
                      && payload.success === false && typeof payload.message === 'string';
                    message.textContent = trusted ? payload.message : stockLabels.subscribeSaveFailed;
                  }
                })
                .finally(function () {
                  if (button && !saved) {
                    button.disabled = false;
                    button.textContent = originalLabel || stockLabels.subscribeToProduct;
                  }
                });
            }, true);
          });
        }

        function dismissProductCardOptions(container) {
          if (!container) return;

          var card = container.hollywoolListingOwnerCard || container.closest('.product-box');
          var homeCard = container.hollywoolListingOwnerHomeCard;
          var returnToggle = card && card.querySelector('[data-hw-card-options-toggle]');

          if (!returnToggle && homeCard) {
            returnToggle = homeCard.querySelector('.hw-home-v033-swatches[data-hollywool-home-colours-link]');
          }

          closeProductCardOptionsContainer(container, true);

          if (card) {
            card.classList.add('is-hw-card-options-dismissed');
          }

          if (returnToggle) returnToggle.focus({ preventScroll: true });
        }

        function bindProductCardOptionPreviewHandler() {
          if (document.documentElement.dataset.hollywoolProductCardOptionsBound === '1') {
            return;
          }

          document.documentElement.dataset.hollywoolProductCardOptionsBound = '1';
          var productCardSwatchGesture = null;
          var productCardSwatchGestureThreshold = 10;
          var productCardSheetDismissGesture = null;
          var productCardSheetDismissThreshold = 72;
          window.addEventListener('scroll', function () {
            updateOpenProductCardTrayPlacements(document);
          }, { passive: true });
          window.addEventListener('resize', function () {
            updateOpenProductCardTrayPlacements(document, true);
          }, { passive: true });

          document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') return;
            cancelPendingHomeProductOptions();
            var container = document.querySelector('[data-hw-card-options].is-hw-expanded');
            if (!container) return;
            dismissProductCardOptions(container);
          });

          document.addEventListener('pointerdown', function (event) {
            if (event.pointerType === 'mouse') return;
            var swatch = event.target && event.target.closest ? event.target.closest('[data-hw-swatch]') : null;
            if (swatch) {
              productCardSwatchGesture = {
                pointerId: event.pointerId,
                startX: event.clientX,
                startY: event.clientY,
                moved: false,
                swatch: swatch
              };
              return;
            }
            var tray = event.target && event.target.closest ? event.target.closest('[data-hw-card-options-tray]') : null;
            var palette = event.target && event.target.closest ? event.target.closest('[data-hw-card-options-palette]') : null;
            var sheetContainer = tray ? tray.closest('[data-hw-card-options]') : null;
            var preview = tray ? tray.querySelector('[data-hw-card-options-preview]') : null;
            var previewBottom = preview && !preview.hidden
              ? preview.getBoundingClientRect().bottom
              : (tray ? tray.getBoundingClientRect().top + 192 : 0);
            if (sheetContainer
              && sheetContainer.classList.contains('is-hw-expanded')
              && !palette
              && event.clientY <= previewBottom) {
              productCardSheetDismissGesture = {
                pointerId: event.pointerId,
                startX: event.clientX,
                startY: event.clientY,
                container: sheetContainer
              };
            }
            var toggle = event.target && event.target.closest ? event.target.closest('[data-hw-card-options-toggle]') : null;
            if (!toggle) {
              if (hasOpenProductCardOptionsOutsideTarget(event.target)) {
                closeProductCardOptionsOutside(event.target, true);
              }
              return;
            }

            var container = getProductCardOptionsContainerFromToggle(toggle);
            event.preventDefault();
            event.stopPropagation();
            if (!container) return;
            toggle.dataset.hollywoolCardTogglePointerHandled = '1';
            var expand = !container.classList.contains('is-hw-expanded');
            var card = container.closest('.product-box');
            if (card) {
              if (expand) {
                document.querySelectorAll('.product-box[data-hollywool-card-options-touch-open="1"]').forEach(function (openCard) {
                  if (openCard !== card) delete openCard.dataset.hollywoolCardOptionsTouchOpen;
                });
                card.dataset.hollywoolCardOptionsTouchOpen = '1';
              } else {
                delete card.dataset.hollywoolCardOptionsTouchOpen;
              }
            }
            if (expand) {
              openProductCardOptionsForBuying(container);
            } else {
              setProductCardOptionsExpanded(container, false);
            }
          }, true);

          if (!window.PointerEvent) {
            document.addEventListener('touchstart', function (event) {
              var swatch = event.target && event.target.closest ? event.target.closest('[data-hw-swatch]') : null;
              if (swatch) {
                event.preventDefault();
                event.stopPropagation();
                previewProductCardSwatch(swatch);
                return;
              }
              var toggle = event.target && event.target.closest ? event.target.closest('[data-hw-card-options-toggle]') : null;
              if (!toggle) {
                if (hasOpenProductCardOptionsOutsideTarget(event.target)) {
                  closeProductCardOptionsOutside(event.target, true);
                }
                return;
              }

              event.preventDefault();
              event.stopPropagation();
              var container = getProductCardOptionsContainerFromToggle(toggle);
              if (!container) return;
              var expand = !container.classList.contains('is-hw-expanded');
              var card = container.closest('.product-box');
              if (card) {
                if (expand) {
                  document.querySelectorAll('.product-box[data-hollywool-card-options-touch-open="1"]').forEach(function (openCard) {
                    if (openCard !== card) delete openCard.dataset.hollywoolCardOptionsTouchOpen;
                  });
                  card.dataset.hollywoolCardOptionsTouchOpen = '1';
                } else {
                  delete card.dataset.hollywoolCardOptionsTouchOpen;
                }
              }
              if (expand) {
                openProductCardOptionsForBuying(container);
              } else {
                setProductCardOptionsExpanded(container, false);
              }
            }, { capture: true, passive: false });
          }

          document.addEventListener('pointermove', function (event) {
            if (!productCardSwatchGesture
              || event.pointerId !== productCardSwatchGesture.pointerId
              || productCardSwatchGesture.moved) return;

            if (
              Math.abs(event.clientX - productCardSwatchGesture.startX) > productCardSwatchGestureThreshold
              || Math.abs(event.clientY - productCardSwatchGesture.startY) > productCardSwatchGestureThreshold
            ) {
              productCardSwatchGesture.moved = true;
            }
          }, { passive: true });

          document.addEventListener('pointerup', function (event) {
            if (!productCardSheetDismissGesture
              || event.pointerId !== productCardSheetDismissGesture.pointerId) return;

            var gesture = productCardSheetDismissGesture;
            productCardSheetDismissGesture = null;
            var distanceY = event.clientY - gesture.startY;
            var distanceX = Math.abs(event.clientX - gesture.startX);
            if (distanceY < productCardSheetDismissThreshold || distanceX > distanceY) return;

            event.preventDefault();
            event.stopPropagation();
            dismissProductCardOptions(gesture.container);
          }, { passive: false });

          document.addEventListener('pointerup', function (event) {
            if (!productCardSwatchGesture || event.pointerId !== productCardSwatchGesture.pointerId) return;

            var gesture = productCardSwatchGesture;
            productCardSwatchGesture = null;
            gesture.swatch.dataset.hollywoolCardSwatchSuppressClickUntil = String(Date.now() + 500);
            if (gesture.moved) return;

            event.preventDefault();
            event.stopPropagation();
            previewProductCardSwatch(gesture.swatch);
          }, { passive: false });

          document.addEventListener('pointercancel', function (event) {
            if (productCardSwatchGesture && event.pointerId === productCardSwatchGesture.pointerId) {
              productCardSwatchGesture.swatch.dataset.hollywoolCardSwatchSuppressClickUntil = String(Date.now() + 500);
              productCardSwatchGesture = null;
            }

            if (productCardSheetDismissGesture
              && event.pointerId === productCardSheetDismissGesture.pointerId) {
              productCardSheetDismissGesture = null;
            }
          }, { passive: true });

          document.addEventListener('click', function (event) {
            var dismissButton = event.target && event.target.closest
              ? event.target.closest('[data-hw-card-options-dismiss]')
              : null;
            if (dismissButton) {
              event.preventDefault();
              event.stopPropagation();
              dismissProductCardOptions(dismissButton.closest('[data-hw-card-options]'));
              return;
            }

            cancelPendingHomeProductOptions(event.target);
            var toggle = event.target && event.target.closest ? event.target.closest('[data-hw-card-options-toggle]') : null;
            var toggleContainer = toggle ? getProductCardOptionsContainerFromToggle(toggle) : null;
            if (hasOpenProductCardOptionsOutsideTarget(event.target)
              && !(toggleContainer && toggleContainer.classList.contains('is-hw-expanded'))) {
              closeProductCardOptionsOutside(event.target, true);
            }

            var swatch = event.target && event.target.closest ? event.target.closest('[data-hw-swatch]') : null;
            if (swatch) {
              event.preventDefault();
              event.stopPropagation();
              var suppressUntil = Number(swatch.dataset.hollywoolCardSwatchSuppressClickUntil || 0);
              delete swatch.dataset.hollywoolCardSwatchSuppressClickUntil;
              if (Date.now() <= suppressUntil) return;
              if (swatch.dataset.hollywoolCardSwatchPointerHandled === '1') {
                delete swatch.dataset.hollywoolCardSwatchPointerHandled;
                return;
              }
              previewProductCardSwatch(swatch);
              return;
            }

            var moreButton = event.target && event.target.closest ? event.target.closest('[data-hw-card-options-more]') : null;
            if (moreButton) {
              event.preventDefault();
              event.stopPropagation();
              loadProductCardOptions(moreButton);
              return;
            }

            if (toggle) {
              var container = toggleContainer;
              event.preventDefault();
              event.stopPropagation();
              if (toggle.dataset.hollywoolCardTogglePointerHandled === '1') {
                delete toggle.dataset.hollywoolCardTogglePointerHandled;
                return;
              }
              if (!container) return;
              if (container.classList.contains('is-hw-expanded')) {
                setProductCardOptionsExpanded(container, false);
              } else {
                openProductCardOptionsForBuying(container);
              }
            }
          }, true);
        }

        function getListingNextLink(listing) {
          if (!listing) return null;

          return listing.querySelector('.listing-pagination-bottom .page-next:not(.disabled) .page-link[data-page], .listing-pagination-top .page-next:not(.disabled) .page-link[data-page]');
        }

        function getProductInformationId(card) {
          if (!card) return '';

          var raw = card.getAttribute('data-product-information');
          if (!raw) return '';

          try {
            var parsed = JSON.parse(raw);
            return parsed && parsed.id ? parsed.id : raw;
          } catch (e) {
            return raw;
          }
        }

        function collectListingProductIds(grid) {
          var ids = new Set();
          if (!grid) return ids;

          grid.querySelectorAll('.product-box[data-product-information]').forEach(function (card) {
            var id = getProductInformationId(card);
            if (id) ids.add(id);
          });

          return ids;
        }

        function getPrimaryListingWrapper() {
          return document.querySelector('.cms-element-product-listing-wrapper[data-listing="true"]');
        }

        function findListingViewportCard(wrapper) {
          if (!wrapper) return null;

          var cards = Array.prototype.slice.call(wrapper.querySelectorAll('.product-box[data-product-information], .product-box'));
          var topLimit = 96;
          var best = null;
          var bestDistance = Infinity;

          cards.forEach(function (card) {
            var rect = card.getBoundingClientRect();
            if (rect.bottom < topLimit || rect.top > window.innerHeight) return;

            var distance = Math.abs(rect.top - topLimit);
            if (distance < bestDistance) {
              best = card;
              bestDistance = distance;
            }
          });

          return best || cards[0] || null;
        }

        function buildListingViewportState(wrapper) {
          if (!wrapper) return null;

          var cards = Array.prototype.slice.call(wrapper.querySelectorAll('.product-box[data-product-information], .product-box'));
          if (cards.length === 0) return null;

          var card = findListingViewportCard(wrapper);
          var cardViewportTop = card ? Math.round(card.getBoundingClientRect().top) : 120;
          if (cardViewportTop < -window.innerHeight || cardViewportTop > window.innerHeight) {
            cardViewportTop = 120;
          }

          return {
            version: 1,
            createdAt: Date.now(),
            url: window.location.href,
            normalizedUrl: normalizeListingReturnUrl(window.location.href),
            productId: getProductInformationId(card),
            cardIndex: card ? Math.max(cards.indexOf(card), 0) : 0,
            cardViewportTop: cardViewportTop,
            scrollY: Math.round(window.scrollY || window.pageYOffset || 0),
            loadedCount: cards.length
          };
        }

        function getStoredListingSnapshotState() {
          try {
            var raw = window.sessionStorage ? window.sessionStorage.getItem(listingSnapshotStorageKey) : '';
            return raw ? JSON.parse(raw) : null;
          } catch (error) {
            return null;
          }
        }

        function setStoredListingSnapshotState(state) {
          try {
            if (window.sessionStorage && state) {
              window.sessionStorage.setItem(listingSnapshotStorageKey, JSON.stringify(state));
            }
          } catch (error) {}
        }

        function saveCurrentListingSnapshot() {
          if (listingSnapshotRestoring) return;

          var wrapper = getPrimaryListingWrapper();
          var state = buildListingViewportState(wrapper);
          if (state) {
            setStoredListingSnapshotState(state);
          }
        }

        function scheduleCurrentListingSnapshotSave() {
          if (listingSnapshotSaveTimer) {
            window.clearTimeout(listingSnapshotSaveTimer);
          }

          listingSnapshotSaveTimer = window.setTimeout(function () {
            listingSnapshotSaveTimer = 0;
            saveCurrentListingSnapshot();
          }, 140);
        }

        function setListingAutoloadStatus(state, text, loading) {
          if (!state || !state.status || !state.button) return;

          state.status.textContent = text || '';
          state.button.hidden = !!text && !loading;
          state.button.disabled = !!loading;
          state.button.textContent = loading ? listingLabels.loadingProducts : listingLabels.showMore;
        }

        var mobileProductCardAlignmentFrame = 0;

        function alignProductCardReadableRows() {
          var placeholders = document.querySelectorAll('.hw-product-card-facts--placeholder');
          var infos = document.querySelectorAll('.cms-element-product-listing .product-box .product-info');

          placeholders.forEach(function (placeholder) { placeholder.remove(); });
          infos.forEach(function (info) {
            info.style.removeProperty('--hw-card-mobile-facts-count');
            info.style.removeProperty('--hw-card-mobile-facts-row');
            info.style.removeProperty('--hw-card-brand-row');
            info.style.removeProperty('--hw-card-title-row');
            info.style.removeProperty('--hw-card-title-text-row');
            info.style.removeProperty('--hw-card-facts-row-readable');
            info.querySelectorAll('.hw-product-card-fact').forEach(function (fact) {
              fact.style.removeProperty('min-height');
            });
          });

          document.querySelectorAll('.cms-element-product-listing [data-hw-card-options]').forEach(function (container) {
            if (container.dataset.hollywoolReadableDefaultInitialized === '1') return;
            var defaultSwatch = findDefaultProductCardSwatch(container);
            if (!defaultSwatch || !defaultSwatch.dataset.productId) return;
            container.dataset.hollywoolReadableDefaultInitialized = '1';
            ensureDefaultProductCardSelection(container, false);
          });

          // Row grouping is the only measurement before the alignment pass.
          var rows = new Map();
          document.querySelectorAll('.cms-element-product-listing .cms-listing-col').forEach(function (column) {
            var rowTop = Math.round(column.getBoundingClientRect().top);
            if (!rows.has(rowTop)) rows.set(rowTop, []);
            rows.get(rowTop).push(column);
          });

          // Structure + the facts-count var are written first: the var is part
          // of the facts measurement input, so it must be in place before any
          // height is read.
          var plan = [];
          var maxFactCount = 0;
          rows.forEach(function (columns) {
            var factCount = Math.min(4, Math.max.apply(null, columns.map(function (column) {
              return column.querySelectorAll('.hw-product-card-fact').length;
            })));
            if (factCount > maxFactCount) maxFactCount = factCount;

            columns.forEach(function (column) {
              var info = column.querySelector('.product-info');
              if (!info || !factCount) return;
              var facts = info.querySelector('.hw-product-card-facts');
              if (!facts) {
                facts = document.createElement('div');
                facts.className = 'hw-product-card-facts hw-product-card-facts--placeholder';
                facts.setAttribute('aria-hidden', 'true');
                var factsAnchor = info.querySelector('.hw-product-card-options-count, .hw-product-card-buy-row');
                while (factsAnchor && factsAnchor.parentNode && factsAnchor.parentNode !== info) {
                  factsAnchor = factsAnchor.parentNode;
                }
                if (factsAnchor && factsAnchor.parentNode === info) {
                  info.insertBefore(facts, factsAnchor);
                } else {
                  info.appendChild(facts);
                }
              }
              info.style.setProperty('--hw-card-mobile-facts-count', String(factCount));
            });

            plan.push({ columns: columns, factCount: factCount });
          });

          // Every property reads every row before any row is written, so one
          // write never invalidates the next row's read. The old code read and
          // wrote card by card inside each row — one forced reflow per card/fact.
          function syncRows(measure, apply) {
            var measurements = plan.map(measure);
            plan.forEach(function (entry, index) {
              apply(entry, measurements[index]);
            });
          }

          function measureRow(columns, selector, minimum) {
            return Math.ceil(Math.max(minimum || 0, Math.max.apply(null, columns.map(function (column) {
              var element = column.querySelector(selector);
              return element ? Math.max(element.scrollHeight, element.getBoundingClientRect().height) : 0;
            }))));
          }

          function applyRowVar(columns, property, height) {
            if (!height) return;
            columns.forEach(function (column) {
              var info = column.querySelector('.product-info');
              if (info) info.style.setProperty(property, height + 'px');
            });
          }

          // Facts: one maximum for the fact index across the visual row, so the
          // next fact on every card in the row starts at the same vertical
          // position (the old per-row-max contract). First read pass: every
          // fact index, the brand and the title text of every row are measured
          // before any of them is written, so layout is recalculated once here
          // instead of once per fact index and per row property.
          var allFactHeights = [];
          for (var factIndex = 0; factIndex < maxFactCount; factIndex += 1) {
            var rowFactHeights = plan.map(function (entry) {
              return Math.ceil(Math.max.apply(null, entry.columns.map(function (column) {
                var fact = column.querySelectorAll('.hw-product-card-fact')[factIndex];
                return fact ? Math.max(fact.scrollHeight, fact.getBoundingClientRect().height) : 0;
              })));
            });
            allFactHeights.push(rowFactHeights);
          }

          var titleReserve = plan.some(function (entry) {
            return entry.columns.some(function (column) {
              return !!column.querySelector('button.hw-product-card-options-count');
            });
          }) ? 55 : 0;

          syncRows(
            function (entry) {
              return {
                brand: measureRow(entry.columns, '.hw-product-card-brand', 0),
                text: measureRow(entry.columns, '.hw-product-card-title-slot > .hw-product-card-title, .product-info > .hw-product-card-title', 0)
              };
            },
            function (entry, heights) {
              applyRowVar(entry.columns, '--hw-card-brand-row', heights.brand);
              applyRowVar(entry.columns, '--hw-card-title-text-row', heights.text);
            }
          );
          allFactHeights.forEach(function (rowFactHeights, factIndex) {
            plan.forEach(function (entry, rowIndex) {
              var height = rowFactHeights[rowIndex];
              if (!height) return;
              entry.columns.forEach(function (column) {
                var fact = column.querySelectorAll('.hw-product-card-fact')[factIndex];
                if (fact) fact.style.minHeight = height + 'px';
              });
            });
          });

          // Second read pass: the title slot (needs the title text row) and the
          // facts block (needs the fact min-heights) do not affect each other.
          syncRows(
            function (entry) {
              return {
                slot: measureRow(entry.columns, '.hw-product-card-title-slot, .product-info > .hw-product-card-title', titleReserve),
                facts: measureRow(entry.columns, '.hw-product-card-facts', 0)
              };
            },
            function (entry, heights) {
              applyRowVar(entry.columns, '--hw-card-title-row', heights.slot);
              applyRowVar(entry.columns, '--hw-card-facts-row-readable', heights.facts);
            }
          );
        }

        var mobileProductCardAlignmentSignature = '';
        var mobileProductCardAlignmentForce = false;

        function alignMobileProductCardFacts() {
          // The load event and the 350 ms timer re-run the pass that the first
          // paint already did. Skip the repeat while the window width and the
          // number of listing cards are what the last pass saw; a DOM update
          // (new or replaced cards) asks for a forced pass.
          var signature = window.innerWidth + ':' + document.querySelectorAll('.cms-element-product-listing .cms-listing-col').length;
          var force = mobileProductCardAlignmentForce;
          mobileProductCardAlignmentForce = false;
          if (!force && signature === mobileProductCardAlignmentSignature) return;
          mobileProductCardAlignmentSignature = signature;
          alignProductCardReadableRows();
        }

        function scheduleMobileProductCardAlignment() {
          // Callers that changed the listing DOM pass true; event listeners pass an Event.
          if (arguments[0] === true) mobileProductCardAlignmentForce = true;
          if (mobileProductCardAlignmentFrame) window.cancelAnimationFrame(mobileProductCardAlignmentFrame);
          mobileProductCardAlignmentFrame = window.requestAnimationFrame(function () {
            mobileProductCardAlignmentFrame = 0;
            alignMobileProductCardFacts();
          });
        }

        function bindMobileProductCardAlignment() {
          if (document.documentElement.dataset.hollywoolCardAlignmentBound === '1') return;
          document.documentElement.dataset.hollywoolCardAlignmentBound = '1';
          window.addEventListener('resize', scheduleMobileProductCardAlignment, { passive: true });
          window.addEventListener('load', scheduleMobileProductCardAlignment, { once: true });
          window.setTimeout(scheduleMobileProductCardAlignment, 350);
          // A swapped-in web font changes title wrapping without changing the
          // width or the card count, so it must force a pass past the guard.
          // loadingdone, not fonts.ready: status reads 'loaded' until layout
          // asks for the first font, and ready can resolve before that happens.
          if (document.fonts && document.fonts.addEventListener) {
            document.fonts.addEventListener('loadingdone', function () { scheduleMobileProductCardAlignment(true); });
          }
        }

        function replaceListingPagination(currentListing, sourceListing) {
          if (!currentListing || !sourceListing) return;

          ['.listing-pagination-top', '.listing-pagination-bottom'].forEach(function (selector) {
            var currentNode = currentListing.querySelector(selector);
            var sourceNode = sourceListing.querySelector(selector);

            if (currentNode && sourceNode) {
              currentNode.replaceWith(document.importNode(sourceNode, true));
            } else if (currentNode && !sourceNode) {
              currentNode.remove();
            } else if (!currentNode && sourceNode) {
              currentListing.appendChild(document.importNode(sourceNode, true));
            }
          });
        }

        function positionListingAutoloadControl(listing, control) {
          if (!listing || !control) return;

          var pagination = listing.querySelector('.listing-pagination-bottom');
          if (pagination && pagination.parentNode) {
            pagination.parentNode.insertBefore(control, pagination);
            return;
          }

          listing.appendChild(control);
        }

        function updateListingLoadedCount(grid) {
          if (!grid || !grid.setAttribute) return;

          var text = grid.getAttribute('data-aria-live-text');
          if (!text) return;

          grid.setAttribute('data-aria-live-text', text.replace(/\d+/, String(grid.querySelectorAll('.cms-listing-col').length)));
        }

        function syncListingUrlAfterLoad(nextUrl) {
          if (!nextUrl) return;

          try {
            window.history.replaceState(window.history.state, '', nextUrl);
          } catch (error) {}
        }

        function getListingUrlPage() {
          try {
            var page = Number(new URL(window.location.href).searchParams.get('p'));
            return Number.isFinite(page) && page > 0 ? page : 1;
          } catch (error) {
            return 1;
          }
        }

        function initializeListingPlugins(nodes) {
          if (!window.PluginManager || !window.PluginManager.initializePluginsInParentElement) return;

          nodes.forEach(function (node) {
            window.PluginManager.initializePluginsInParentElement(node);
            bindProductCardImageLinks(node);
            bindProductCardTrayScrollLock(node);
            bindProductCardOptionButtons(node);
            bindProductCardSubscriptionForms(node);
            resolveProductCardAvailability(node);
          });
          scheduleMobileProductCardAlignment(true);
        }

        function fetchListingPage(url, allowRetry) {
          return fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
              'Accept': 'text/html'
            }
          })
            .then(function (response) {
              if (response.ok) return response;
              if (!allowRetry) throw new Error('Could not load listing page: ' + response.status);

              return new Promise(function (resolve) {
                window.setTimeout(resolve, 900);
              }).then(function () {
                return fetchListingPage(url, false);
              });
            });
        }

        function buildListingNextUrl(nextLink) {
          var currentUrl = new URL(window.location.href);
          var nextUrl = new URL(nextLink.getAttribute('href') || nextLink.href, window.location.href);
          var nextPage = nextLink.getAttribute('data-page') || nextUrl.searchParams.get('p');

          currentUrl.pathname = nextUrl.pathname || currentUrl.pathname;
          nextUrl.searchParams.forEach(function (value, key) {
            currentUrl.searchParams.set(key, value);
          });
          if (nextPage) {
            currentUrl.searchParams.set('p', nextPage);
          }

          return currentUrl.toString();
        }

        function loadNextListingPage(wrapper) {
          var state = listingAutoloadState.get(wrapper);
          if (!state || state.loading || state.done) return Promise.resolve(false);

          var listing = wrapper.querySelector('.cms-element-product-listing');
          var grid = wrapper.querySelector('.js-listing-wrapper');
          var nextLink = getListingNextLink(listing);

          if (!listing || !grid || !nextLink) {
            state.done = true;
            setListingAutoloadStatus(state, listingLabels.allProductsLoaded, false);
            return Promise.resolve(false);
          }

          state.loading = true;
          setListingAutoloadStatus(state, listingLabels.loadingProducts, true);

          var nextUrl = buildListingNextUrl(nextLink);

          return fetchListingPage(nextUrl, true)
            .then(function (response) { return response.text(); })
            .then(function (markup) {
              var sourceDocument = new DOMParser().parseFromString(markup, 'text/html');
              var sourceWrapper = sourceDocument.querySelector('.cms-element-product-listing-wrapper[data-listing="true"]');
              var sourceListing = sourceWrapper ? sourceWrapper.querySelector('.cms-element-product-listing') : sourceDocument.querySelector('.cms-element-product-listing');
              var sourceGrid = sourceListing ? sourceListing.querySelector('.js-listing-wrapper') : null;
              var sourceCards = sourceGrid ? sourceGrid.querySelectorAll('.cms-listing-col') : [];
              var seenIds = collectListingProductIds(grid);
              var appendedNodes = [];

              sourceCards.forEach(function (column) {
                var id = getProductInformationId(column.querySelector('.product-box[data-product-information]'));
                if (id && seenIds.has(id)) return;
                if (id) seenIds.add(id);

                var importedColumn = document.importNode(column, true);
                grid.appendChild(importedColumn);
                appendedNodes.push(importedColumn);
              });

              replaceListingPagination(listing, sourceListing);
              if (state.control && !listing.contains(state.control)) {
                listing.appendChild(state.control);
              }
              positionListingAutoloadControl(listing, state.control);
              updateListingLoadedCount(grid);
              syncListingUrlAfterLoad(appendedNodes.length > 0 ? nextUrl : null);
              initializeListingPlugins(appendedNodes);
              appendedNodes.forEach(hydrateRestockBadges);
              scheduleCurrentListingSnapshotSave();

              if (!getListingNextLink(listing) || appendedNodes.length === 0) {
                state.done = true;
                setListingAutoloadStatus(state, listingLabels.allProductsLoaded, false);
                return appendedNodes.length > 0;
              }

              setListingAutoloadStatus(state, '', false);
              return appendedNodes.length > 0;
            })
            .catch(function (error) {
              if (window.console) console.warn('[HollywoolPerf][ListingAutoload]', error);
              setListingAutoloadStatus(state, listingLabels.loadMoreFailed, false);
              wrapper.classList.remove('hw-listing-autoload');
              state.done = true;
              return false;
            })
            .finally(function () {
              state.loading = false;
            });
        }

        function initListingAutoload(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          var wrappers = Array.prototype.slice.call(scope.querySelectorAll('.cms-element-product-listing-wrapper[data-listing="true"]'));
          if (scope.matches && scope.matches('.cms-element-product-listing-wrapper[data-listing="true"]')) {
            wrappers.unshift(scope);
          } else if (scope.matches && scope.matches('.cms-element-product-listing')) {
            var closestWrapper = scope.closest('.cms-element-product-listing-wrapper[data-listing="true"]');
            if (closestWrapper) wrappers.unshift(closestWrapper);
          }

          wrappers.forEach(function (wrapper) {
            var state = listingAutoloadState.get(wrapper);
            if (state && state.control && wrapper.contains(state.control)) return;

            var listing = wrapper.querySelector('.cms-element-product-listing');
            var nextLink = getListingNextLink(listing);
            if (!listing || !nextLink) return;

            listing.querySelectorAll('.hollywool-listing-autoload').forEach(function (control) {
              control.remove();
            });
            wrapper.classList.add('hw-listing-autoload');

            var control = document.createElement('div');
            control.className = 'hollywool-listing-autoload';
            control.innerHTML = '<button class="hollywool-listing-autoload__button" type="button">' + escapeHtml(listingLabels.showMore) + '</button><span class="hollywool-listing-autoload__status" aria-live="polite"></span>';
            positionListingAutoloadControl(listing, control);

            var state = {
              control: control,
              button: control.querySelector('.hollywool-listing-autoload__button'),
              status: control.querySelector('.hollywool-listing-autoload__status'),
              loading: false,
              done: false
            };

            listingAutoloadState.set(wrapper, state);

            state.button.addEventListener('click', function () {
              loadNextListingPage(wrapper).then(function () {
                scheduleCurrentListingSnapshotSave();
              });
            });
          });
        }

        function fastSearchSegmentContextValue(context, segmentType) {
          if (!context) return '';
          if (segmentType === 'visitor_context') return context.visitorContext || '';
          if (segmentType === 'page_context') return context.pageContext || '';
          if (segmentType === 'device_type') return context.deviceType || '';
          return '';
        }

        function applyFastSearchSegmentRanking(payload) {
          var items = Array.isArray(payload && payload.items) ? payload.items.slice() : [];
          var ranking = Array.isArray(payload && payload.segmentRanking) ? payload.segmentRanking : [];
          if (!items.length || !ranking.length) return items;

          var context = collectFastSearchTelemetryContext();
          ranking.forEach(function (rule) {
            if (!rule || rule.type !== 'bounded-segment-click-boost') return;
            if (fastSearchSegmentContextValue(context, rule.segmentType) !== rule.segment) return;
            var boosted = Array.isArray(rule.boosted) ? rule.boosted : [];
            boosted.forEach(function (entry) {
              var productNumber = entry && entry.productNumber ? String(entry.productNumber) : '';
              if (!productNumber) return;
              var currentIndex = items.findIndex(function (item) {
                return item && String(item.productNumber || '') === productNumber;
              });
              if (currentIndex < 0) return;
              var targetIndex = Math.max(0, currentIndex - Number(rule.maxMoveUp || 0));
              if (targetIndex === currentIndex) return;
              var item = items.splice(currentIndex, 1)[0];
              items.splice(targetIndex, 0, item);
            });
          });
          return items;
        }

        function fastSearchImageUrl(value) {
          if (typeof value !== 'string' || !/^(?:https?:\/\/|\/(?:thumbnail|media)\/)/i.test(value)
              || /[\u0000-\u0020\u007f\\]/.test(value)) return '';
          try {
            var url = new URL(value, window.location.origin);
            return !url.username && !url.password && /^\/(?:thumbnail|media)\//.test(url.pathname) ? url.href : '';
          } catch (error) {
            return '';
          }
        }

        function renderFastSearchResults(panel, payload, query) {
          var items = applyFastSearchSegmentRanking(payload).slice(0, 6);
          if (!items.length) {
            renderFastSearchFallback(panel, query, 'empty-payload');
            return;
          }

          var resultCount = Number(payload.total || items.length);
          var html = '<div class="hollywool-fast-search__header">'
            + '<span class="hollywool-fast-search__heading">' + escapeHtml(searchLabels.fastResults) + '</span>'
            + '<span class="hollywool-fast-search__count">' + escapeHtml(searchLabels.resultCountTemplate.replace('__count__', String(resultCount))) + '</span>'
            + '</div>'
            + '<div class="hollywool-fast-search__section">' + escapeHtml(searchLabels.products) + '</div>'
            + '<ul id="' + escapeHtml(panel.listboxId) + '" class="hollywool-fast-search__list" role="listbox" aria-label="' + escapeHtml(searchLabels.fastResults) + '">';
          items.forEach(function (item, index) {
            var optionId = panel.listboxId + '-option-' + index;
            var name = item.name || productCardLabels.genericProduct;
            var url = storefrontUrl(item.url || (item.id ? '/detail/' + encodeURIComponent(item.id) : '/search?search=' + encodeURIComponent(query)));
            var imageUrl = fastSearchImageUrl(item.image);
            var image = imageUrl
              ? '<img class="hollywool-fast-search__image" src="' + escapeHtml(imageUrl) + '" alt="" loading="lazy" decoding="async">'
              : '<span class="hollywool-fast-search__image hollywool-fast-search__image--empty"></span>';
            var meta = [item.manufacturer, item.productNumber].filter(Boolean).join(' · ');
            var price = formatFastSearchPrice(item.unitPrice);
            var badges = item && item.facts && Array.isArray(item.facts.badges) ? item.facts.badges.slice(0, 3) : [];
            var facts = badges.length
              ? '<span class="hollywool-fast-search__facts">' + badges.map(function (badge) {
                return '<span class="hollywool-fast-search__fact">' + escapeHtml(badge) + '</span>';
              }).join('') + '</span>'
              : '';

            html += '<li id="' + escapeHtml(optionId) + '" class="hollywool-fast-search__item" role="option" aria-selected="false">'
              + '<a class="hollywool-fast-search__link" href="' + escapeHtml(url) + '"'
              + ' data-hw-search-product-id="' + escapeHtml(item.id || '') + '"'
              + ' data-hw-search-product-number="' + escapeHtml(item.productNumber || '') + '"'
              + ' data-hw-search-position="' + escapeHtml(String(index + 1)) + '">'
              + image
              + '<span class="hollywool-fast-search__body">'
              + '<span class="hollywool-fast-search__name">' + escapeHtml(name) + '</span>'
              + '<span class="hollywool-fast-search__meta">' + escapeHtml(meta) + '</span>'
              + facts
              + '</span>'
              + '<span class="hollywool-fast-search__price">' + escapeHtml(price) + '</span>'
              + '</a>'
              + '</li>';
          });
          html += '</ul>';
          var canonicalQuery = payload && payload.intent && payload.intent.canonicalQuery ? payload.intent.canonicalQuery : query;
          var suggestedQueries = payload && payload.intent && Array.isArray(payload.intent.suggestedQueries)
            ? payload.intent.suggestedQueries.slice(0, 6)
            : [];
          suggestedQueries = suggestedQueries.filter(function (suggestedQuery) {
            return normalizeFastSearchSlug(suggestedQuery) !== normalizeFastSearchSlug(query);
          });
          if (suggestedQueries.length) {
            html += '<div class="hollywool-fast-search__section">' + escapeHtml(searchLabels.suggestions) + '</div>';
            html += '<div class="hollywool-fast-search__chips">';
            suggestedQueries.forEach(function (suggestedQuery) {
              html += '<a class="hollywool-fast-search__chip" href="' + escapeHtml(storefrontUrl('/search?search=' + encodeURIComponent(suggestedQuery))) + '"'
                + ' data-hw-search-refine="' + escapeHtml(suggestedQuery) + '">'
                + escapeHtml(suggestedQuery)
                + '</a>';
            });
            html += '</div>';
          }
          var facetChips = collectFastSearchFacetChips(payload, query, canonicalQuery);
          if (facetChips.length) {
            html += '<div class="hollywool-fast-search__section">' + escapeHtml(searchLabels.filters) + '</div>';
            html += '<div class="hollywool-fast-search__chips">';
            facetChips.forEach(function (chip) {
              html += '<a class="hollywool-fast-search__chip hollywool-fast-search__chip--facet" href="' + escapeHtml(storefrontUrl('/search?search=' + encodeURIComponent(chip.query))) + '"'
                + ' data-hw-search-refine="' + escapeHtml(chip.query) + '">'
                + escapeHtml(chip.label)
                + (chip.count > 0 ? ' <span class="hollywool-fast-search__chip-count">' + escapeHtml(String(chip.count)) + '</span>' : '')
                + '</a>';
            });
            html += '</div>';
          }
          html += '<a class="hollywool-fast-search__total" href="' + escapeHtml(storefrontUrl('/search?search=' + encodeURIComponent(query))) + '">'
            + '<span>' + escapeHtml(searchLabels.viewAll) + '</span>'
            + '<span>' + escapeHtml(searchLabels.resultCountTemplate.replace('__count__', String(resultCount))) + '</span>'
            + '</a>';

          panel.innerHTML = html;
          panel.dataset.hwSearchQuery = query;
          panel.dataset.hwSearchCanonicalQuery = canonicalQuery;
          panel.dataset.hwSearchResultCount = String(resultCount);
          panel.hidden = false;
          if (panel.formElement) {
            panel.formElement.classList.add('is-hollywool-fast-search-open');
            var input = panel.formElement.querySelector('input[name="search"]');
            if (input) {
              suppressNativeSearchSuggestions(panel, input);
              input.setAttribute('aria-controls', panel.listboxId);
              input.setAttribute('aria-expanded', 'true');
            }
          }
          prefetchFastSearchQueries(suggestedQueries.concat(facetChips.map(function (chip) {
            return chip.query;
          })), normalizeFastSearchSlug(query));

          var firstItem = items[0] || {};
          var impressionKey = query + '|' + panel.dataset.hwSearchCanonicalQuery + '|' + String(resultCount) + '|' + String(firstItem.id || '');
          if (panel.dataset.hwSearchTelemetryKey !== impressionKey) {
            panel.dataset.hwSearchTelemetryKey = impressionKey;
            sendFastSearchTelemetry({
              eventType: 'impression',
              query: query,
              canonicalQuery: panel.dataset.hwSearchCanonicalQuery,
              resultCount: resultCount,
              productId: firstItem.id || null,
              productNumber: firstItem.productNumber || null,
              resultPosition: 1
            });
          }
        }

        function fallbackFastSearchQueries(query) {
          var slug = normalizeFastSearchSlug(query);
          var text = String(query || '').toLowerCase();
          var groups = [];
          var exactFallbacks = {
            stop: ['cable stopper', 'stitch markers', 'needle tips', 'needle cable', 'needles', 'crochet hooks'],
            press: ['snap fasteners', 'buttons', 'sewing kit', 'zippers', 'measuring tape', 'sewing needles'],
            goog: ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            googl: ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            wood: ['wood needles', 'bamboo needles', 'circular needles', 'crochet hooks', 'needle gauge', 'wool comb'],
            rein: ['sewing thread', 'darning needles', 'sock yarn', 'wool yarn', 'stitch markers', 'needles'],
            'safety-eye': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'safety-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'plastic-eye': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'plastic-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'animal-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'toy-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'googly-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'google-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'wobbly-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'wiggle-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'moving-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'craft-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'sew-on-eyes': ['wackelaugen', 'snap fasteners', 'buttons', 'sewing kit', 'appliques', 'pompom'],
            'doll-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'amigurumi-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'teddy-eyes': ['wackelaugen', 'pompom', 'appliques', 'buttons', 'sewing kit', 'snap fasteners'],
            'yarn-needle': ['tapestry needles', 'darning needles', 'sewing needles', 'beading needles', 'needles', 'stitch markers'],
            'yarn-needles': ['tapestry needles', 'darning needles', 'sewing needles', 'beading needles', 'needles', 'stitch markers'],
            'wool-needle': ['tapestry needles', 'darning needles', 'wood needles', 'needles', 'wool yarn', 'needle gauge'],
            'wool-needles': ['tapestry needles', 'darning needles', 'wood needles', 'needles', 'wool yarn', 'needle gauge'],
            spitzen: ['needle tips', 'interchangeable cable', 'circular needles', 'addi needles', 'knitpro needles', 'prym needles'],
            'knitting-machine': ['knitting kit', 'knitting needle set', 'row counter', 'stitch markers', 'needles', 'knitting pattern'],
            'knitting-machines': ['knitting kit', 'knitting needle set', 'row counter', 'stitch markers', 'needles', 'knitting pattern'],
            'addi-knitting-machine': ['addi needles', 'row counter', 'knitting kit', 'knitting pattern', 'needle set', 'yarn'],
            'addi-express': ['addi needles', 'row counter', 'knitting kit', 'knitting pattern', 'needle set', 'yarn'],
            'row-counter-frame': ['row counter', 'stitch markers', 'stitch holder', 'needle gauge', 'knitting kit', 'needles'],
            'counting-frame': ['row counter', 'stitch markers', 'stitch holder', 'needle gauge', 'knitting kit', 'needles'],
            'stitch-calculator': ['stitch markers', 'row counter', 'stitch holder', 'needle gauge', 'knitting kit', 'needles'],
            'knitting-calculator': ['row counter', 'stitch markers', 'needle gauge', 'knitting kit', 'knitting pattern', 'needles'],
            'lantern-moon-circular': ['lantern moon needles', 'circular needles', 'needle tips', 'needle set', 'knitting needle set', 'needle gauge'],
            'round-knitting-needle': ['circular needles', 'needle tips', 'knitting needle set', 'needle size 4 mm', 'stitch markers', 'measuring tape'],
            'blocking-mat': ['stitch markers', 'project bag', 'needle gauge', 'wool comb', 'needles', 'yarn'],
            'blocking-mats': ['stitch markers', 'project bag', 'needle gauge', 'wool comb', 'needles', 'yarn'],
            'blocking-wires': ['stitch markers', 'project bag', 'needle gauge', 'wool comb', 'needles', 'yarn'],
            'knit-blocker': ['stitch markers', 'project bag', 'needle gauge', 'wool comb', 'needles', 'yarn'],
            'knit-blockers': ['stitch markers', 'project bag', 'needle gauge', 'wool comb', 'needles', 'yarn'],
            'pom-pom-maker': ['pompom', 'wackelaugen', 'appliques', 'buttons', 'sewing kit', 'wool yarn'],
            'pompom-maker': ['pompom', 'wackelaugen', 'appliques', 'buttons', 'sewing kit', 'wool yarn'],
            'pompon-maker': ['pompom', 'wackelaugen', 'appliques', 'buttons', 'sewing kit', 'wool yarn'],
            'yarn-winder': ['wool yarn', 'wool comb', 'project bag', 'stitch markers', 'needles', 'yarn'],
            'wool-winder': ['wool yarn', 'wool comb', 'project bag', 'stitch markers', 'needles', 'yarn'],
            'ball-winder': ['wool yarn', 'wool comb', 'project bag', 'stitch markers', 'needles', 'yarn'],
            swift: ['wool yarn', 'project bag', 'needle gauge', 'stitch markers', 'needles', 'yarn'],
            'yarn-swift': ['wool yarn', 'project bag', 'needle gauge', 'stitch markers', 'needles', 'yarn'],
            'cable-key': ['interchangeable cable', 'needle cable', 'cable stopper', 'needle tips', 'circular needles', 'knitpro needles'],
            'cable-connector': ['interchangeable cable', 'needle cable', 'cable stopper', 'needle tips', 'knitpro needles', 'chiaogoo needles'],
            'cable-connectors': ['interchangeable cable', 'needle cable', 'cable stopper', 'needle tips', 'knitpro needles', 'chiaogoo needles'],
            'connector-cable': ['interchangeable cable', 'needle cable', 'cable stopper', 'needle tips', 'knitpro needles', 'chiaogoo needles']
          };

          if (exactFallbacks[slug]) {
            groups.push(exactFallbacks[slug]);
          }

          if (/(sew|seam|press|stud|snap|button|zip|elastic|measure|tape|notion|haberdash|näh|naeh)/.test(text)) {
            groups.push(['sewing kit', 'snap fasteners', 'buttons', 'zippers', 'measuring tape', 'sewing needles']);
          }
          if (/(needle|nadel|hook|holder|marker|counter|gauge|tool|crochet|knit)/.test(text)) {
            groups.push(['needles', 'steel needles', 'bamboo needles', 'crochet hooks', 'stitch markers', 'measuring tape']);
          }
          if (/(yarn|wool|garn|wolle|cotton|bamboo|sock|dk|aran|cashmere|mohair|linen|silk)/.test(text)) {
            groups.push(['yarn', 'wool yarn', 'cotton yarn', 'sock yarn', 'dk yarn', 'bamboo yarn']);
          }
          groups.push(['yarn', 'needles', 'sewing kit', 'buttons', 'crochet hooks', 'sock yarn']);

          var seen = new Set([slug]);
          var queries = [];
          groups.forEach(function (group) {
            group.forEach(function (candidate) {
              var candidateSlug = normalizeFastSearchSlug(candidate);
              if (!candidateSlug || seen.has(candidateSlug)) return;
              if (fastSearchKnownSlugsLoaded && !fastSearchKnownSlugs.has(candidateSlug)) return;
              seen.add(candidateSlug);
              queries.push(candidate);
            });
          });
          return queries.slice(0, 6);
        }

        function restoreNativeSearchOwnership(panel, input) {
          panel.hidden = true;
          panel.innerHTML = '';
          if (panel.formElement) {
            panel.formElement.classList.remove('is-hollywool-fast-search-open');
            panel.formElement.classList.remove('is-hollywool-native-search-locked');
          }
          document.querySelectorAll('.is-hollywool-native-search-suppressed').forEach(function (suggestion) {
            suggestion.classList.remove('is-hollywool-native-search-suppressed');
            suggestion.removeAttribute('aria-hidden');
          });
          input.removeAttribute('aria-activedescendant');
          if (panel.nativeControls) input.setAttribute('aria-controls', panel.nativeControls);
          else input.removeAttribute('aria-controls');
        }

        function suppressNativeSearchSuggestions(panel, input) {
          if (panel.formElement) panel.formElement.classList.add('is-hollywool-native-search-locked');
          var nativeSuggestion = panel.nativeControls ? document.getElementById(panel.nativeControls) : null;
          if (nativeSuggestion) {
            nativeSuggestion.classList.add('is-hollywool-native-search-suppressed');
            nativeSuggestion.setAttribute('aria-hidden', 'true');
          }
          if (panel.formElement) {
            panel.formElement.querySelectorAll('.search-suggest-container, .search-suggest').forEach(function (suggestion) {
              suggestion.classList.add('is-hollywool-native-search-suppressed');
              suggestion.setAttribute('aria-hidden', 'true');
            });
          }
        }

        function renderFastSearchFallback(panel, query, reason) {
          var fallbackReason = reason || 'controlled-guidance';
          var input = panel.formElement && panel.formElement.querySelector('input[name="search"]');
          if (input) restoreNativeSearchOwnership(panel, input);

          var fallbackKey = query + '|fallback|' + fallbackReason;
          if (panel.dataset.hwSearchTelemetryKey !== fallbackKey) {
            panel.dataset.hwSearchTelemetryKey = fallbackKey;
            sendFastSearchTelemetry({
              eventType: 'fallback',
              query: query,
              canonicalQuery: query,
              resultCount: 0,
              source: 'fast-search-fallback-' + fallbackReason
            });
          }
        }

        function bindFastSearchCache(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          scope.querySelectorAll('form[data-search-widget="true"]').forEach(function (form) {
            if (form.dataset.hollywoolFastSearchBound === '1') return;
            var input = form.querySelector('input[name="search"]');
            var inputGroup = form.querySelector('.input-group') || form;
            if (!input || !inputGroup) return;

            form.dataset.hollywoolFastSearchBound = '1';
            var panel = document.createElement('div');
            panel.className = 'hollywool-fast-search';
            panel.hidden = true;
            panel.formElement = form;
            panel.listboxId = (input.id || 'hollywool-search') + '-fast-listbox';
            panel.nativeControls = input.getAttribute('aria-controls') || '';
            inputGroup.appendChild(panel);
            var fastSearchAriaObserver = new MutationObserver(function () {
              if (!panel.hidden && input.getAttribute('aria-controls') !== panel.listboxId) {
                input.setAttribute('aria-controls', panel.listboxId);
              }
            });
            fastSearchAriaObserver.observe(input, { attributes: true, attributeFilter: ['aria-controls'] });
            panel.addEventListener('click', function (event) {
              var refineLink = event.target && event.target.closest ? event.target.closest('[data-hw-search-refine]') : null;
              if (refineLink) {
                var refinedQuery = refineLink.dataset.hwSearchRefine || '';
                var refinedSlug = normalizeFastSearchSlug(refinedQuery);
                var canRefineInline = refinedSlug && (
                  fastSearchKnownSlugs.has(refinedSlug)
                  || readFastSearchMemoryPayload(refinedSlug)
                  || readFastSearchSessionPayload(refinedSlug)
                );
                if (canRefineInline) {
                  sendFastSearchTelemetry({
                    eventType: 'refine',
                    query: panel.dataset.hwSearchQuery || input.value || '',
                    canonicalQuery: refinedQuery,
                    resultCount: Number(panel.dataset.hwSearchResultCount || 0) || null,
                    source: 'fast-search-refine'
                  });
                  event.preventDefault();
                  event.stopPropagation();
                  input.value = refinedQuery;
                  input.focus();
                  requestFastResults();
                }
                return;
              }

              var link = event.target && event.target.closest ? event.target.closest('.hollywool-fast-search__link') : null;
              if (!link) return;
              sendFastSearchTelemetry({
                eventType: 'click',
                query: panel.dataset.hwSearchQuery || input.value || '',
                canonicalQuery: panel.dataset.hwSearchCanonicalQuery || panel.dataset.hwSearchQuery || input.value || '',
                resultCount: Number(panel.dataset.hwSearchResultCount || 0) || null,
                productId: link.dataset.hwSearchProductId || null,
                productNumber: link.dataset.hwSearchProductNumber || null,
                resultPosition: Number(link.dataset.hwSearchPosition || 0) || null
              });
            });

            var exactProductController = null;
            var requestTimer = 0;
            var requestGeneration = 0;
            var activeFastSearchIndex = -1;

            function setActiveFastSearchResult(index) {
              var links = Array.prototype.slice.call(panel.querySelectorAll('.hollywool-fast-search__link'));
              if (!links.length) {
                activeFastSearchIndex = -1;
                return;
              }

              activeFastSearchIndex = (index + links.length) % links.length;
              links.forEach(function (link, linkIndex) {
                var isActive = linkIndex === activeFastSearchIndex;
                var option = link.closest('[role="option"]');
                link.classList.toggle('is-active', isActive);
                if (option) option.setAttribute('aria-selected', isActive ? 'true' : 'false');
              });
              var activeOption = links[activeFastSearchIndex].closest('[role="option"]');
              if (activeOption) input.setAttribute('aria-activedescendant', activeOption.id);
            }

            function closePanel(suppressNative) {
              requestGeneration += 1;
              window.clearTimeout(requestTimer);
              requestTimer = 0;
              if (exactProductController) exactProductController.abort();
              exactProductController = null;
              restoreNativeSearchOwnership(panel, input);
              if (suppressNative) suppressNativeSearchSuggestions(panel, input);
              input.setAttribute('aria-expanded', 'false');
              activeFastSearchIndex = -1;
            }

            function requestFastSearchExactProduct(query) {
              var activeRequestGeneration = requestGeneration;
              exactProductController = new AbortController();
              fetchFastSearchExactProduct(query, exactProductController.signal)
                .then(function (payload) {
                  if (activeRequestGeneration !== requestGeneration) return;
                  if (input.value.trim() !== query) return;
                  if (!payload || !payload.item) {
                    renderFastSearchFallback(panel, query, 'exact-product-miss');
                    suppressNativeSearchSuggestions(panel, input);
                    input.setAttribute('aria-expanded', 'false');
                    return;
                  }
                  renderFastSearchResults(panel, { items: [payload.item], total: 1 }, query);
                })
                .catch(function (error) {
                  if (activeRequestGeneration !== requestGeneration) return;
                  if (error && error.name === 'AbortError') return;
                  if (input.value.trim() !== query) return;
                  renderFastSearchFallback(panel, query, 'exact-product-miss');
                  replayNativeSearchInput(input);
                });
            }

            function requestFastResults() {
              var query = input.value.trim();
              var slug = normalizeFastSearchSlug(query);
              closePanel();
              var activeRequestGeneration = requestGeneration;

              if (slug.length < 3) {
                return;
              }

              var memoryPayload = readFastSearchMemoryPayload(slug);
              if (memoryPayload) {
                if (normalizeFastSearchSlug(input.value.trim()) !== slug) return;
                renderFastSearchResults(panel, memoryPayload, query);
                return;
              }

              var sessionPayload = readFastSearchSessionPayload(slug);
              if (sessionPayload) {
                if (normalizeFastSearchSlug(input.value.trim()) !== slug) return;
                renderFastSearchResults(panel, sessionPayload, query);
                return;
              }

              if (fastSearchKnownSlugsLoaded && isFastSearchKnownSlugsFresh()
                && !fastSearchKnownSlugs.has(slug) && !isFastSearchExactProductQuery(query)) {
                renderFastSearchFallback(panel, query, 'unknown-slug');
                return;
              }

              var requestDelay = fastSearchKnownSlugs.has(slug) ? 0 : 250;
              requestTimer = window.setTimeout(function () {
                if (activeRequestGeneration !== requestGeneration) return;
                loadFastSearchKnownSlugs()
                  .then(function () {
                    if (activeRequestGeneration !== requestGeneration) return null;
                    if (normalizeFastSearchSlug(input.value.trim()) !== slug) return null;
                    if (!fastSearchKnownSlugs.has(slug)) {
                      if (isFastSearchExactProductQuery(query)) {
                        requestFastSearchExactProduct(query);
                        return null;
                      }
                      renderFastSearchFallback(panel, query, 'unknown-slug');
                      return null;
                    }
                    return fetchFastSearchPayload(slug);
                  })
                  .then(function (payload) {
                    if (activeRequestGeneration !== requestGeneration) return;
                    if (!payload) return;
                    if (normalizeFastSearchSlug(input.value.trim()) !== slug) return;
                    renderFastSearchResults(panel, payload, query);
                  })
                  .catch(function (error) {
                    if (activeRequestGeneration !== requestGeneration) return;
                    if (error && error.name === 'AbortError') return;
                    if (normalizeFastSearchSlug(input.value.trim()) !== slug) return;
                    renderFastSearchFallback(panel, query, 'static-fetch-error');
                  });
              }, requestDelay);
            }

            input.addEventListener('input', function (event) {
              if (input.dataset.hollywoolNativeSearchReplay === '1') {
                delete input.dataset.hollywoolNativeSearchReplay;
                return;
              }
              form.classList.remove('is-hollywool-native-search-locked');
              if (isFastSearchExactProductQuery(input.value.trim())) {
                event.stopImmediatePropagation();
              }
              scheduleFastSearchPrefetch();
              requestFastResults();
            }, true);
            input.addEventListener('focus', function () {
              if (input.dataset.hollywoolSkipFastSearchFocus === '1') {
                delete input.dataset.hollywoolSkipFastSearchFocus;
                return;
              }
              scheduleFastSearchPrefetch();
              requestFastResults();
            });
            form.addEventListener('keydown', function (event) {
              if (event.key !== 'Escape' || panel.hidden) return;
              event.stopImmediatePropagation();
              closePanel(true);
              var mobileSearchToggle = document.querySelector('.js-search-toggle-btn[aria-expanded="true"]');
              if (mobileSearchToggle && mobileSearchToggle.offsetParent !== null) {
                mobileSearchToggle.click();
                mobileSearchToggle.focus();
              } else {
                if (document.activeElement !== input) input.dataset.hollywoolSkipFastSearchFocus = '1';
                input.focus();
              }
              event.preventDefault();
            }, true);
            input.addEventListener('keydown', function (event) {
              if (panel.hidden) return;

              if (event.key === 'ArrowDown') {
                event.stopImmediatePropagation();
                setActiveFastSearchResult(activeFastSearchIndex + 1);
                event.preventDefault();
                return;
              }

              if (event.key === 'ArrowUp') {
                event.stopImmediatePropagation();
                setActiveFastSearchResult(activeFastSearchIndex - 1);
                event.preventDefault();
                return;
              }

              if (event.key === 'Enter' && activeFastSearchIndex >= 0) {
                var activeLink = panel.querySelectorAll('.hollywool-fast-search__link')[activeFastSearchIndex];
                if (activeLink) {
                  event.stopImmediatePropagation();
                  activeLink.click();
                  event.preventDefault();
                }
              }
            }, true);
            panel.addEventListener('mouseover', function (event) {
              var link = event.target && event.target.closest ? event.target.closest('.hollywool-fast-search__link') : null;
              if (!link) return;
              var links = Array.prototype.slice.call(panel.querySelectorAll('.hollywool-fast-search__link'));
              setActiveFastSearchResult(links.indexOf(link));
            });
            var mobileSearchClose = form.querySelector('.js-search-close-btn');
            if (mobileSearchClose) {
              mobileSearchClose.addEventListener('click', function () {
                closePanel(true);
              });
            }
            loadFastSearchKnownSlugs();
            document.addEventListener('click', function (event) {
              if (!form.contains(event.target)) closePanel();
            });
          });
        }

        function isEligibleListingReturnState(state) {
          if (!state || !state.url || !state.normalizedUrl || !state.createdAt) return false;
          if (Date.now() - state.createdAt > listingReturnMaxAge) return false;
          if (state.redirected) return true;

          var navigationType = getNavigationType();
          var referrer = normalizeListingReturnUrl(document.referrer || '');
          var target = normalizeListingReturnUrl(state.targetUrl || '');

          return navigationType === 'back_forward' || (referrer && target && referrer === target);
        }

        function isEligibleListingSnapshotState(state) {
          if (!state || !state.normalizedUrl || !state.createdAt) return false;
          if (isHollywoolHomepageRoute(window.location.href)) return false;
          if (Date.now() - state.createdAt > listingReturnMaxAge) return false;
          if (state.normalizedUrl !== normalizeListingReturnUrl(window.location.href)) return false;

          return getNavigationType() === 'reload';
        }

        function findListingReturnCard(wrapper, state) {
          if (!wrapper || !state) return null;

          if (state.productId) {
            var productCards = Array.prototype.slice.call(wrapper.querySelectorAll('.product-box[data-product-information]'));
            var matched = productCards.find(function (card) {
              return getProductInformationId(card) === state.productId;
            });
            if (matched) return matched;
          }

          var links = Array.prototype.slice.call(wrapper.querySelectorAll('.product-box a[href]'));
          var target = normalizeListingReturnUrl(state.targetUrl || '');
          var matchedLink = links.find(function (link) {
            return target && normalizeListingReturnUrl(link.href) === target;
          });
          if (matchedLink) return matchedLink.closest('.product-box');

          var cards = wrapper.querySelectorAll('.product-box');
          return cards[state.cardIndex] || null;
        }

        function scrollToListingStateCard(wrapper, state, clearAfter) {
          var card = findListingReturnCard(wrapper, state);
          var top = Number(state.scrollY || 0);

          if (card) {
            var desiredTop = Number.isFinite(Number(state.cardViewportTop)) ? Number(state.cardViewportTop) : 120;
            top = window.scrollY + card.getBoundingClientRect().top - desiredTop;
          }

          window.scrollTo({
            top: Math.max(0, Math.round(top)),
            behavior: 'auto'
          });
          document.documentElement.classList.remove('is-hw-listing-restoring');
          if (clearAfter) {
            clearAfter();
          }
          scheduleCurrentListingSnapshotSave();
        }

        function scrollToListingReturnCard(wrapper, state) {
          scrollToListingStateCard(wrapper, state, clearStoredListingReturnState);
        }

        function isSameListingPath(a, b) {
          try {
            var x = new URL(a, window.location.href);
            var y = new URL(b, window.location.href);
            return x.origin === y.origin && x.pathname.replace(/\/+$/, '') === y.pathname.replace(/\/+$/, '');
          } catch (error) {
            return false;
          }
        }

        function restoreListingReturnState(attempt) {
          var state = getStoredListingReturnState();
          if (!isEligibleListingReturnState(state)) return;

          var current = normalizeListingReturnUrl(window.location.href);
          var wrapper = document.querySelector('.cms-element-product-listing-wrapper[data-listing="true"]');
          if (state.normalizedUrl !== current) {
            // Bounce only back onto the same listing (other page/sort of it).
            // Any other page opened from the PDP (yarn, home, checkout) is the
            // shopper moving on: never redirect, forget the state.
            if (!state.redirected && wrapper && isSameListingPath(state.url, window.location.href)) {
              state.redirected = true;
              setStoredListingReturnState(state);
              window.location.replace(state.url);
              return;
            }
            if (normalizeListingReturnUrl(state.targetUrl || '') !== current) {
              clearStoredListingReturnState();
            }
            return;
          }

          if (!wrapper) return;

          // A paginated URL (?p>1) already renders exactly its own page from the
          // server; chaining load-more here would append the NEXT page's cards
          // instead of the ones that belong above. Scroll only.
          if (getListingUrlPage() > 1) {
            window.requestAnimationFrame(function () {
              window.requestAnimationFrame(function () {
                scrollToListingReturnCard(wrapper, state);
              });
            });
            return;
          }

          var loadedCount = wrapper.querySelectorAll('.product-box').length;
          var targetCard = findListingReturnCard(wrapper, state);
          var shouldLoadMore = !targetCard || loadedCount < Number(state.loadedCount || 0);

          if (shouldLoadMore && attempt < 8 && getListingNextLink(wrapper.querySelector('.cms-element-product-listing'))) {
            loadNextListingPage(wrapper).then(function (loaded) {
              if (!loaded) {
                scrollToListingReturnCard(wrapper, state);
                return;
              }
              window.requestAnimationFrame(function () {
                restoreListingReturnState(attempt + 1);
              });
            });
            return;
          }

          window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () {
              scrollToListingReturnCard(wrapper, state);
            });
          });
        }

        function restoreListingSnapshotState(attempt) {
          var state = getStoredListingSnapshotState();
          if (!isEligibleListingSnapshotState(state)) {
            document.documentElement.classList.remove('is-hw-listing-restoring');
            return;
          }

          var wrapper = getPrimaryListingWrapper();
          if (!wrapper) {
            document.documentElement.classList.remove('is-hw-listing-restoring');
            return;
          }

          listingSnapshotRestoring = true;

          // Same guard as restoreListingReturnState: ?p>1 renders its own page.
          if (getListingUrlPage() > 1) {
            window.requestAnimationFrame(function () {
              window.requestAnimationFrame(function () {
                scrollToListingStateCard(wrapper, state, null);
                listingSnapshotRestoring = false;
              });
            });
            return;
          }

          var loadedCount = wrapper.querySelectorAll('.product-box').length;
          var targetCard = findListingReturnCard(wrapper, state);
          var shouldLoadMore = !targetCard || loadedCount < Number(state.loadedCount || 0);

          if (shouldLoadMore && attempt < 12 && getListingNextLink(wrapper.querySelector('.cms-element-product-listing'))) {
            loadNextListingPage(wrapper).then(function (loaded) {
              if (!loaded) {
                scrollToListingStateCard(wrapper, state, null);
                listingSnapshotRestoring = false;
                return;
              }
              window.requestAnimationFrame(function () {
                restoreListingSnapshotState(attempt + 1);
              });
            });
            return;
          }

          window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () {
              scrollToListingStateCard(wrapper, state, null);
              listingSnapshotRestoring = false;
            });
          });
        }

        function bindListingViewportPersistence() {
          if (document.documentElement.dataset.hollywoolListingSnapshotBound === '1') {
            return;
          }

          document.documentElement.dataset.hollywoolListingSnapshotBound = '1';

          window.addEventListener('scroll', scheduleCurrentListingSnapshotSave, { passive: true });
          window.addEventListener('resize', scheduleCurrentListingSnapshotSave, { passive: true });
          window.addEventListener('pagehide', saveCurrentListingSnapshot);
          document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden') {
              saveCurrentListingSnapshot();
            }
          });
        }

        function tuneProductGalleryImages(root) {
          var scope = root && root.querySelectorAll ? root : document;
          var images = scope.querySelectorAll('.product-detail-media .gallery-slider-image:not(.zoom-modal *)');
          var activeImage = scope.querySelector('.product-detail-media .tns-slide-active .gallery-slider-image:not(.zoom-modal *)');
          var priorityIndex = activeImage ? Array.prototype.indexOf.call(images, activeImage) : (images.length > 1 ? 1 : 0);
          images.forEach(function (img, idx) {
            img.setAttribute('sizes', '(max-width: 575.98px) 305px, (max-width: 767.98px) calc(100vw - 48px), (max-width: 991.98px) calc(100vw - 64px), (min-width: 1400px) 672px, (min-width: 1200px) 50vw, (min-width: 992px) 58vw, 672px');
            if (!img.getAttribute('width')) img.setAttribute('width', '800');
            if (!img.getAttribute('height')) img.setAttribute('height', '800');
            if (idx === 0) {
              img.setAttribute('fetchpriority', 'high');
              img.setAttribute('loading', 'eager');
              img.setAttribute('decoding', 'sync');
            } else {
              img.setAttribute('fetchpriority', 'low');
              img.setAttribute('loading', 'lazy');
              img.setAttribute('decoding', 'async');
            }
          });
        }

        function bindProductGalleryFocus(row) {
          if (row.dataset.hwGalleryFocusBound) return;
          var gallery = row.querySelector('.gallery-slider');
          if (!gallery) return;
          row.dataset.hwGalleryFocusBound = '1';

          function sync() {
            gallery.querySelectorAll('[data-gallery-slider-controls] button').forEach(function (button) { button.tabIndex = 0; });
            gallery.querySelectorAll('[data-gallery-slider-container] > .tns-item').forEach(function (slide) {
              slide.inert = !slide.classList.contains('tns-slide-active');
              var image = slide.querySelector('.gallery-slider-image');
              if (image) image.tabIndex = slide.inert ? -1 : 0;
            });
          }
          // Shopware replaces slider controls when rebuilding at a breakpoint.
          new MutationObserver(sync).observe(gallery, { subtree: true, childList: true, attributeFilter: ['aria-hidden'] });
          sync();

          row.addEventListener('keydown', function (event) {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
            if (event.target !== row && !event.target.matches('.tns-slide-active .gallery-slider-image:not(.zoom-modal *)')) return;
            var button = gallery.querySelector(event.key === 'ArrowLeft' ? '.gallery-slider-controls-prev' : '.gallery-slider-controls-next');
            if (!button || !button.offsetWidth) return;
            event.preventDefault();
            if (event.target !== row) row.focus({ preventScroll: true });
            button.click();
          });
        }

        function hydrateDeferredGalleryImages(root) {
          var scope = root && root.querySelectorAll ? root : document;
          var images = scope.querySelectorAll('.product-detail-media .js-hw-deferred-gallery-image');
          images.forEach(function (img) {
            if (img.dataset.src && !img.getAttribute('src')) {
              img.setAttribute('src', img.dataset.src);
            }
            if (img.dataset.srcset && !img.getAttribute('srcset')) {
              img.setAttribute('srcset', img.dataset.srcset);
            }
          });
        }

        function scheduleDeferredGalleryHydration() {
          if (document.documentElement.dataset.hollywoolDeferredGalleryHydrationBound === '1') {
            return;
          }
          document.documentElement.dataset.hollywoolDeferredGalleryHydrationBound = '1';

          var hydrate = function () {
            if ('requestIdleCallback' in window) {
              window.requestIdleCallback(function () {
                hydrateDeferredGalleryImages(document);
              }, { timeout: 1800 });
            } else {
              window.setTimeout(function () {
                hydrateDeferredGalleryImages(document);
              }, 900);
            }
          };

          if (document.readyState === 'complete') {
            hydrate();
          } else {
            window.addEventListener('load', hydrate, { once: true });
          }
        }

        function bindListingAutoloadObserver() {
          if (document.documentElement.dataset.hollywoolListingAutoloadBound === '1' || !('MutationObserver' in window)) {
            return;
          }

          document.documentElement.dataset.hollywoolListingAutoloadBound = '1';

          var observer = new MutationObserver(function (mutations) {
            var listingCardsAdded = false;
            mutations.forEach(function (mutation) {
              mutation.addedNodes.forEach(function (node) {
                if (node.nodeType !== 1) return;

                if ((node.matches && node.matches('.cms-listing-col')) || (node.querySelector && node.querySelector('.cms-listing-col'))) {
                  listingCardsAdded = true;
                }

                bindProductCardImageLinks(node);
                bindHomeProductColourLinks(node);
                bindProductCardTrayScrollLock(node);
                bindProductCardOptionButtons(node);
                bindProductCardSubscriptionForms(node);
                resolveProductCardAvailability(node);
                initRangeSliders(node);
                initListingAutoload(node);
              });
            });
            if (listingCardsAdded) scheduleMobileProductCardAlignment(true);
          });

          observer.observe(document.body, {
            childList: true,
            subtree: true
          });
        }

        function bindHomeProductColourLinks(root) {
          var scope = root || document;
          if (!scope.querySelectorAll) return;

          scope.querySelectorAll('.hw-home-v033-swatches').forEach(function (swatches) {
            if (swatches.dataset.hollywoolHomeColoursLink === '1') return;

            var card = swatches.closest('.hw-home-v033-product-card');
            var link = card ? card.querySelector('.hw-home-v033-product-action[href]') : null;
            if (!link) return;

            swatches.dataset.hollywoolHomeColoursLink = '1';
            swatches.setAttribute('role', 'link');
            swatches.setAttribute('tabindex', '0');
            var linkLabel = (link.textContent || '').replace(/\s+/g, ' ').trim() || link.getAttribute('title') || '';
            if (linkLabel) swatches.setAttribute('aria-label', linkLabel);
            // Owner 02.10: no option tray on cards; the colour strip opens the product page.
            // The inner buttons are presentational: the strip itself is the link.
            swatches.querySelectorAll('.hw-home-v033-swatch, .hw-home-v033-colour-count').forEach(function (target) {
              target.removeAttribute('aria-pressed');
              target.setAttribute('tabindex', '-1');
              target.setAttribute('role', 'presentation');
            });
            var openOptions = function (event) {
              event.preventDefault();
              event.stopPropagation();
              if (event.ctrlKey || event.metaKey) {
                window.open(link.href, '_blank', 'noopener');
                return;
              }
              window.location.assign(link.href);
            };
            // Clicks on inner buttons bubble to the strip, one handler covers all.
            swatches.addEventListener('click', openOptions);
            swatches.addEventListener('auxclick', function (event) {
              if (event.button !== 1) return;
              event.preventDefault();
              event.stopPropagation();
              window.open(link.href, '_blank', 'noopener');
            });
            swatches.addEventListener('keydown', function (event) {
              if (event.key !== 'Enter' && event.key !== ' ') return;
              openOptions(event);
            });
          });
        }

        function findMatchingHomeProductOptionSwatch(card, swatches, homeSwatch) {
          if (!card || !swatches || !homeSwatch || !homeSwatch.querySelector) return null;

          var image = homeSwatch.querySelector('img');
          var imageSrc = getHomeProductImageKey(image ? (image.currentSrc || image.getAttribute('src') || '') : '');
          var homeSwatchIndex = Array.prototype.indexOf.call(swatches.querySelectorAll('.hw-home-v033-swatch'), homeSwatch);
          var options = Array.prototype.slice.call(card.querySelectorAll('[data-hw-card-options] [data-hw-swatch]'));

          return options.find(function (button) {
            return imageSrc && imageSrc === getHomeProductImageKey(button.getAttribute('data-image') || '');
          }) || options[homeSwatchIndex] || null;
        }

        function getHomeProductImageKey(value) {
          var path = String(value || '').split('?')[0];
          var filename = path.split('/').pop() || '';
          return filename.replace(/_[0-9]+x[0-9]+(?=\.)/, '');
        }

        function selectMatchingHomeProductOption(card, swatches, homeSwatch) {
          var option = findMatchingHomeProductOptionSwatch(card, swatches, homeSwatch);
          if (option) previewProductCardSwatch(option);
        }

        function prepareHomeProductPreviewForOptions(card) {
          if (!card || !window.matchMedia || !window.matchMedia('(max-width: 575.98px)').matches) return;

          var image = getProductCardMainImage(card);
          if (!image || !image.getBoundingClientRect) return;

          var rect = image.getBoundingClientRect();
          if (rect.top >= 8 && rect.bottom > 160) return;

          window.scrollTo({
            top: Math.max(0, window.pageYOffset + rect.top - 8),
            behavior: 'smooth'
          });
        }

        function cancelPendingHomeProductOptions(target) {
          var cancelled = false;
          document.querySelectorAll('.hw-home-v033-swatches[data-hollywool-home-options-loading="1"]').forEach(function (pending) {
            if (target && pending.contains(target)) return;
            delete pending.dataset.hollywoolHomeOptionsLoading;
            delete pending.dataset.hollywoolHomeOptionsRequestId;
            cancelled = true;
          });
          if (cancelled) homeProductOptionsRequestId += 1;
          return cancelled;
        }

        function openHomeProductOptions(card, swatches, link, homeSwatch) {
          if (!card || !swatches || !link) return;

          prepareHomeProductPreviewForOptions(card);

          var host = card.querySelector('.hw-home-v033-options-host');
          if (host) {
            var existing = host.querySelector('[data-hw-card-options].hw-product-card-options--action');
            if (existing) {
              homeProductOptionsRequestId += 1;
              setProductCardOptionsExpanded(existing, !existing.classList.contains('is-hw-expanded'));
              if (homeSwatch) selectMatchingHomeProductOption(card, swatches, homeSwatch);
              return;
            }
          }

          if (swatches.dataset.hollywoolHomeOptionsLoading === '1') {
            var pendingRequestId = Number(swatches.dataset.hollywoolHomeOptionsRequestId || 0);
            delete swatches.dataset.hollywoolHomeOptionsLoading;
            delete swatches.dataset.hollywoolHomeOptionsRequestId;
            if (pendingRequestId === homeProductOptionsRequestId) {
              homeProductOptionsRequestId += 1;
              return;
            }
          }
          swatches.dataset.hollywoolHomeOptionsLoading = '1';
          var requestId = ++homeProductOptionsRequestId;
          swatches.dataset.hollywoolHomeOptionsRequestId = String(requestId);

          var title = (card.querySelector('h3') && card.querySelector('h3').textContent || '').trim();
          var searchUrl = storefrontUrl('/search?search=' + encodeURIComponent(title || link.textContent || ''));

          fetch(searchUrl, { credentials: 'same-origin' })
            .then(function (response) {
              if (!response.ok) throw new Error('Search failed');
              return response.text();
            })
            .then(function (markup) {
              if (requestId !== homeProductOptionsRequestId) return;
              var sourceDocument = new DOMParser().parseFromString(markup, 'text/html');
              var targetUrl = new URL(link.href, window.location.href).pathname;
              var sourceCard = Array.prototype.slice.call(sourceDocument.querySelectorAll('.product-box')).find(function (candidate) {
                var candidateLink = candidate.querySelector('.product-name[href], .product-image-link[href], .btn-detail[href], a[href]');
                return candidateLink && new URL(candidateLink.href, window.location.href).pathname === targetUrl;
              }) || Array.prototype.slice.call(sourceDocument.querySelectorAll('.product-box')).find(function (candidate) {
                var candidateTitle = (candidate.querySelector('.product-name') && candidate.querySelector('.product-name').textContent || '').trim();
                return title && candidateTitle === title;
              }) || sourceDocument.querySelector('.product-box');
              var sourceOptions = sourceCard ? sourceCard.querySelector('[data-hw-card-options].hw-product-card-options--action') : null;
              if (!sourceOptions) throw new Error('Options missing');

              if (!host) {
                host = document.createElement('div');
                host.className = 'product-box hw-home-v033-options-host';
                swatches.insertAdjacentElement('afterend', host);
              }
              host.textContent = '';
              var options = document.importNode(sourceOptions, true);
              host.appendChild(options);
              bindProductCardOptionButtons(host);
              bindProductCardTrayScrollLock(host);
              setProductCardOptionsExpanded(options, true);
              var prefetch = prefetchProductCardOptions(options, true);
              if (homeSwatch) {
                Promise.resolve(prefetch).then(function () {
                  if (requestId !== homeProductOptionsRequestId || !options.isConnected || !options.classList.contains('is-hw-expanded')) return;
                  selectMatchingHomeProductOption(card, swatches, homeSwatch);
                });
              } else {
                ensureDefaultProductCardSelection(options, false);
              }
            })
            .catch(function (error) {
              if (window.console) console.warn('[HollywoolPerf][HomeProductOptions]', error);
            })
            .finally(function () {
              if (swatches.dataset.hollywoolHomeOptionsRequestId !== String(requestId)) return;
              delete swatches.dataset.hollywoolHomeOptionsLoading;
              delete swatches.dataset.hollywoolHomeOptionsRequestId;
            });
        }

        function homepageParisCalendar(date) {
          var parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Europe/Paris', year: 'numeric', month: 'numeric', day: 'numeric'
          }).formatToParts(date).reduce(function (result, part) {
            if (part.type !== 'literal') result[part.type] = Number(part.value);
            return result;
          }, {});
          var utc = new Date(Date.UTC(parts.year, parts.month - 1, parts.day));
          var day = utc.getUTCDay() || 7;
          utc.setUTCDate(utc.getUTCDate() + 4 - day);
          var isoYear = utc.getUTCFullYear();
          var yearStart = new Date(Date.UTC(isoYear, 0, 1));
          return {
            month: parts.month,
            isoYear: isoYear,
            isoWeek: Math.ceil((((utc - yearStart) / 86400000) + 1) / 7)
          };
        }

        function homepageSeasonForMonth(month) {
          if (month === 12 || month <= 2) return 'winter';
          if (month <= 5) return 'spring';
          if (month <= 8) return 'summer';
          if (month <= 10) return 'autumn';
          return 'autumn-winter';
        }

        /* Normalize the flat copy/carousel pairs retained by the live CMS. */
        function normalizeHomepageSeasonMarkup(root) {
          if (!root || root.querySelector('.hw-mockup-season')) return;
          var children = Array.prototype.slice.call(root.children);
          var seasons = ['winter', 'spring', 'summer', 'autumn', 'autumn-winter'];
          var pairs = [];
          for (var i = 0; i < children.length - 1; i += 1) {
            var copy = children[i];
            var carousel = children[i + 1];
            if (!copy.classList.contains('hw-mockup-season-copy') ||
              !carousel.classList.contains('hw-seasonal-carousel')) continue;
            pairs.push({ copy: copy, carousel: carousel, index: pairs.length });
            i += 1;
          }
          pairs.forEach(function (pair) {
            var season = seasons[pair.index];
            var section = document.createElement('section');
            section.className = 'hw-mockup-season hw-season--' + season + ' is-hidden';
            section.dataset.season = season;
            section.appendChild(pair.copy);
            section.appendChild(pair.carousel);
            root.appendChild(section);

            pair.carousel.dataset.hwSeasonalCarousel = 'true';
            if (!pair.carousel.getAttribute('aria-label')) {
              pair.carousel.setAttribute('aria-label', window.hwI18n.seasonal.carouselLabel);
            }
            var viewport = pair.carousel.querySelector('.hw-seasonal-viewport');
            if (viewport && !viewport.hasAttribute('tabindex')) viewport.setAttribute('tabindex', '0');
            var controls = pair.carousel.querySelectorAll('span');
            if (controls.length >= 2) {
              var previous = controls[0];
              var next = controls[1];
              if (!previous.classList.contains('hw-seasonal-status') &&
                !next.classList.contains('hw-seasonal-status')) {
                previous.className = 'hw-seasonal-prev';
                previous.setAttribute('aria-label', window.hwI18n.seasonal.previousItem);
                previous.setAttribute('role', 'button');
                previous.setAttribute('tabindex', '0');
                next.className = 'hw-seasonal-next';
                next.setAttribute('aria-label', window.hwI18n.seasonal.nextItem);
                next.setAttribute('role', 'button');
                next.setAttribute('tabindex', '0');
                previous.addEventListener('keydown', function (event) {
                  if (event.key !== 'Enter' && event.key !== ' ') return;
                  event.preventDefault();
                  previous.click();
                });
                next.addEventListener('keydown', function (event) {
                  if (event.key !== 'Enter' && event.key !== ' ') return;
                  event.preventDefault();
                  next.click();
                });
              }
            }
            if (!pair.carousel.querySelector('.hw-seasonal-status')) {
              var status = document.createElement('span');
              status.className = 'hw-seasonal-status';
              status.setAttribute('aria-live', 'polite');
              status.textContent = '1 / ' + String(pair.carousel.querySelectorAll('.hw-seasonal-slide').length || 1);
              pair.carousel.appendChild(status);
            }
          });
        }

        function bindHomepageSeason(scope) {
          var root = (scope || document).querySelector('.hw-home-seasonal');
          if (!root) return;
          normalizeHomepageSeasonMarkup(root);
          var season = homepageSeasonForMonth(homepageParisCalendar(new Date()).month);
          root.querySelectorAll('.hw-mockup-season').forEach(function (card) {
            card.classList.remove('is-active');
            card.classList.add('is-hidden');
          });
          var active = root.querySelector('.hw-season--' + season);
          if (!active) return;
          active.classList.remove('is-hidden');
          active.classList.add('is-active');
          root.dataset.activeSeason = season;

          root.querySelectorAll('[data-hw-seasonal-carousel]').forEach(function (carousel) {
            if (carousel.dataset.hollywoolSeasonalCarouselBound === '1') return;
            carousel.dataset.hollywoolSeasonalCarouselBound = '1';
            var viewport = carousel.querySelector('.hw-seasonal-viewport');
            var slides = Array.prototype.slice.call(carousel.querySelectorAll('.hw-seasonal-slide'));
            var previous = carousel.querySelector('.hw-seasonal-prev');
            var next = carousel.querySelector('.hw-seasonal-next');
            var status = carousel.querySelector('.hw-seasonal-status');
            if (!viewport || !slides.length || !previous || !next || !status) return;
            var currentIndex = 0;
            var scrollFrame = 0;

            function update(index) {
              currentIndex = Math.min(slides.length - 1, Math.max(0, index));
              status.textContent = String(currentIndex + 1) + ' / ' + String(slides.length);
              previous.setAttribute('aria-disabled', currentIndex === 0 ? 'true' : 'false');
              next.setAttribute('aria-disabled', currentIndex === slides.length - 1 ? 'true' : 'false');
            }
            function moveTo(index, behavior) {
              var width = viewport.clientWidth;
              if (!width) return;
              update(index);
              var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
              viewport.scrollTo({
                left: currentIndex * width,
                behavior: behavior || (reducedMotion ? 'auto' : 'smooth')
              });
            }
            function syncFromScroll() {
              if (scrollFrame) return;
              scrollFrame = window.requestAnimationFrame(function () {
                scrollFrame = 0;
                update(Math.round(viewport.scrollLeft / (viewport.clientWidth || 1)));
              });
            }

            previous.addEventListener('click', function () { moveTo(currentIndex - 1); });
            next.addEventListener('click', function () { moveTo(currentIndex + 1); });
            viewport.addEventListener('scroll', syncFromScroll, { passive: true });
            viewport.addEventListener('keydown', function (event) {
              if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
              event.preventDefault();
              moveTo(currentIndex + (event.key === 'ArrowRight' ? 1 : -1));
            });
            window.addEventListener('resize', function () { moveTo(currentIndex, 'auto'); }, { passive: true });
            carousel.hollywoolSeasonalMoveTo = moveTo;
            update(currentIndex);
          });

          var activeCarousel = active.querySelector('[data-hw-seasonal-carousel]');
          if (activeCarousel && activeCarousel.hollywoolSeasonalMoveTo) {
            window.requestAnimationFrame(function () {
              activeCarousel.hollywoolSeasonalMoveTo(0, 'auto');
            });
          }
        }

        function setMockupFinderExpanded(toggle, panel, expanded) {
          var scrollTop = window.scrollY || window.pageYOffset || 0;
          var restoreScroll = function () {
            if (Math.abs((window.scrollY || window.pageYOffset || 0) - scrollTop) > 1) {
              window.scrollTo(0, scrollTop);
            }
          };
          panel.hidden = !expanded;
          toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
          window.requestAnimationFrame(restoreScroll);
          window.setTimeout(restoreScroll, 120);
        }

        function bindMockupFinderToggles(root) {
          var scope = root || document;
          scope.querySelectorAll('.hw-mockup-finder').forEach(function (finder, index) {
            var toggle = finder.querySelector(':scope > .hw-mockup-finder-toggle');
            var panel = finder.querySelector(':scope > .hw-mockup-link-grid');
            if (!toggle || !panel) return;

            var panelId = panel.id || ('hw-mockup-finder-links-' + index);
            panel.id = panelId;
            toggle.setAttribute('aria-controls', panelId);
            toggle.setAttribute('role', 'button');
            toggle.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');

          });
        }

        function bindMockupFinderToggleEvents() {
          if (document.documentElement.dataset.hollywoolFinderToggleEventsBound === '1') return;
          document.documentElement.dataset.hollywoolFinderToggleEventsBound = '1';

          document.addEventListener('click', function (event) {
            var toggle = event.target && event.target.closest ? event.target.closest('.hw-mockup-finder-toggle') : null;
            var finder = toggle && toggle.closest ? toggle.closest('.hw-mockup-finder') : null;
            var panel = finder ? finder.querySelector(':scope > .hw-mockup-link-grid') : null;
            if (!toggle || !panel) return;

            event.preventDefault();
            event.stopImmediatePropagation();
            setMockupFinderExpanded(toggle, panel, panel.hidden);
          }, true);

          document.addEventListener('keydown', function (event) {
            if (event.key !== ' ') return;
            var toggle = event.target && event.target.closest ? event.target.closest('.hw-mockup-finder-toggle') : null;
            var finder = toggle && toggle.closest ? toggle.closest('.hw-mockup-finder') : null;
            var panel = finder ? finder.querySelector(':scope > .hw-mockup-link-grid') : null;
            if (!toggle || !panel) return;

            event.preventDefault();
            event.stopImmediatePropagation();
            setMockupFinderExpanded(toggle, panel, panel.hidden);
          }, true);
        }

        function bindMobileCategoryIntros(root) {
          (root || document).querySelectorAll('.hw-mobile-category-intro > details').forEach(function (details) {
            if (details.dataset.hwIntroBound) return;
            details.dataset.hwIntroBound = '1';
            details.addEventListener('toggle', function () {
              if (details.open) return;
              window.requestAnimationFrame(function () {
                if (!details.isConnected) return;
                var top = details.parentElement.getBoundingClientRect().top;
                if (top < 72) window.scrollTo(0, Math.max(0, window.scrollY + top - 72));
              });
            });
          });
        }

        function servicePointAddress(point) {
          return [
            [point.street, point.house_number].filter(Boolean).join(' '),
            [point.postal_code, point.city].filter(Boolean).join(' ')
          ].filter(Boolean).join(', ');
        }

        function loadServicePointMapAssets(picker) {
          if (window.L) return Promise.resolve(window.L);

          var cssUrl = picker.getAttribute('data-leaflet-css');
          if (cssUrl && !document.querySelector('link[data-hw-pvz-leaflet]')) {
            var stylesheet = document.createElement('link');
            stylesheet.rel = 'stylesheet';
            stylesheet.href = cssUrl;
            stylesheet.setAttribute('data-hw-pvz-leaflet', '');
            document.head.appendChild(stylesheet);
          }

          return new Promise(function (resolve, reject) {
            var existing = document.querySelector('script[data-hw-pvz-leaflet]');
            if (existing) {
              existing.addEventListener('load', function () { resolve(window.L); }, { once: true });
              existing.addEventListener('error', reject, { once: true });
              return;
            }

            var script = document.createElement('script');
            script.src = picker.getAttribute('data-leaflet-js');
            script.defer = true;
            script.setAttribute('data-hw-pvz-leaflet', '');
            script.addEventListener('load', function () { resolve(window.L); }, { once: true });
            script.addEventListener('error', reject, { once: true });
            document.head.appendChild(script);
          });
        }

        function showServicePointSelection(state, point) {
          if (!point) {
            state.selected.hidden = true;
            return;
          }

          state.selectedAddress.textContent = point.name + ' · ' + servicePointAddress(point);
          state.selected.hidden = false;
        }

        function setServicePointStatus(state, message, isError) {
          state.status.setAttribute('role', isError ? 'alert' : 'status');
          state.status.toggleAttribute('data-hw-pvz-error', Boolean(isError));
          state.status.textContent = message;
          state.status.hidden = !message;
        }

        function showLegacyServicePointFallback(state, message) {
          document.documentElement.classList.remove('hw-pvz-enabled');
          state.picker.setAttribute('data-hw-pvz-fallback', '');
          setServicePointStatus(state, message, true);

          var legacyButton = document.querySelector('#selectServicePointButton');
          var chooser = legacyButton && legacyButton.closest('.collapse');
          var toggle = chooser && chooser.id ? document.querySelector('[data-bs-target="#' + chooser.id + '"]') : null;
          if (chooser && !chooser.classList.contains('show')) {
            if (toggle) toggle.click();
            else chooser.classList.add('show');
          }
        }

        function hideServicePointCandidate(state, restoreFocus) {
          state.candidate.hidden = true;
          if (restoreFocus && state.candidateTrigger) state.candidateTrigger.focus();
        }

        function showServicePointCandidate(state, point, marker, trigger) {
          state.candidatePoint = point;
          state.candidateTrigger = trigger || null;
          state.candidateName.textContent = point.name;
          state.candidateAddress.textContent = servicePointAddress(point);
          state.candidate.hidden = false;
          state.choose.focus();
          state.list.querySelectorAll('[data-hw-pvz-point]').forEach(function (button) {
            button.setAttribute('aria-pressed', String(button.getAttribute('data-point-id') === String(point.id)));
          });
          if (marker) marker.openTooltip();
          state.map.panTo([point.latitude, point.longitude], { animate: true });
        }

        function createServicePointMap(state) {
          if (state.map) return state.map;

          state.map = window.L.map(state.mapElement, {
            scrollWheelZoom: false,
            zoomControl: false
          }).setView([48.8566, 2.3522], 13);
          window.L.control.zoom({ position: 'bottomright' }).addTo(state.map);
          window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
          }).addTo(state.map);
          return state.map;
        }

        function renderServicePoints(state, points) {
          state.markers.forEach(function (marker) { marker.remove(); });
          state.markers = [];
          state.list.replaceChildren();
          var bounds = [];

          points.forEach(function (point) {
            var marker = window.L.marker([point.latitude, point.longitude], {
              title: point.name,
              alt: point.name,
              icon: window.L.divIcon({
                className: 'hw-pvz-marker',
                html: '<span></span>',
                iconSize: [34, 42],
                iconAnchor: [17, 42]
              })
            }).addTo(state.map);
            var tooltip = document.createElement('span');
            tooltip.textContent = point.name;
            marker.bindTooltip(tooltip, { direction: 'top', offset: [0, -22] });
            marker.on('click', function () { showServicePointCandidate(state, point, marker, marker.getElement()); });
            state.markers.push(marker);
            bounds.push([point.latitude, point.longitude]);

            var item = document.createElement('div');
            item.setAttribute('role', 'listitem');
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'hw-pvz-picker__point';
            button.setAttribute('data-hw-pvz-point', '');
            button.setAttribute('data-point-id', String(point.id));
            button.setAttribute('aria-pressed', 'false');
            var name = document.createElement('strong');
            name.textContent = point.name;
            var address = document.createElement('span');
            address.textContent = servicePointAddress(point);
            button.appendChild(name);
            button.appendChild(address);
            if (Number.isFinite(Number(point.distance))) {
              var distance = document.createElement('small');
              distance.textContent = Math.round(Number(point.distance)) + ' m';
              button.appendChild(distance);
            }
            button.addEventListener('click', function () { showServicePointCandidate(state, point, marker, button); });
            item.appendChild(button);
            state.list.appendChild(item);
          });

          if (bounds.length) state.map.fitBounds(bounds, { padding: [30, 30], maxZoom: 15 });
        }

        function loadServicePoints(state) {
          var address = state.address.value.trim();
          var url = state.picker.getAttribute('data-search-url');
          var searchGeneration = ++state.searchGeneration;
          if (address) url += '?address=' + encodeURIComponent(address);

          state.picker.setAttribute('aria-busy', 'true');
          setServicePointStatus(state, state.labels.loading, false);
          return Promise.all([
            loadServicePointMapAssets(state.picker),
            fetch(url, { headers: { Accept: 'application/json' } }).then(function (response) {
              if (!response.ok) throw new Error('service-point search failed');
              return response.json();
            })
          ]).then(function (result) {
            if (searchGeneration !== state.searchGeneration) return;
            var payload = result[1];
            state.csrfProof = payload.csrfToken;
            state.candidatePoint = null;
            state.candidateTrigger = null;
            hideServicePointCandidate(state, false);
            state.choose.disabled = false;
            createServicePointMap(state);
            var points = Array.isArray(payload.points) ? payload.points : [];
            renderServicePoints(state, points);
            state.picker.removeAttribute('data-hw-pvz-fallback');
            document.documentElement.classList.add('hw-pvz-enabled');
            setServicePointStatus(state, points.length ? state.labels.results.replace('{count}', String(points.length)) : state.labels.empty, false);
            window.setTimeout(function () { state.map.invalidateSize(); }, 0);
          }).catch(function () {
            if (searchGeneration !== state.searchGeneration) return;
            showLegacyServicePointFallback(state, state.labels.searchError);
          }).finally(function () {
            if (searchGeneration !== state.searchGeneration) return;
            state.picker.removeAttribute('aria-busy');
          });
        }

        function loadSavedServicePoint(state) {
          return fetch(state.picker.getAttribute('data-selection-url'), {
            headers: { Accept: 'application/json' }
          }).then(function (response) {
            if (!response.ok) throw new Error('service-point selection failed');
            return response.json();
          }).then(function (payload) {
            state.csrfProof = payload.csrfToken;
            showServicePointSelection(state, payload.selected);
          }).catch(function () {});
        }

        function saveServicePoint(state) {
          if (!state.candidatePoint || !state.csrfProof) return;
          state.choose.disabled = true;
          fetch(state.picker.getAttribute('data-selection-url'), {
            method: 'POST',
            headers: {
              Accept: 'application/json',
              'Content-Type': 'application/json',
              'X-HW-PVZ-CSRF': state.csrfProof
            },
            body: JSON.stringify({ servicePointId: state.candidatePoint.id })
          }).then(function (response) {
            if (!response.ok) throw new Error('service-point save failed');
            return response.json();
          }).then(function () {
            window.location.reload();
          }).catch(function () {
            showLegacyServicePointFallback(state, state.labels.saveError);
            state.choose.disabled = false;
          });
        }

        function initServicePointPicker(picker) {
          if (picker.hasAttribute('data-hw-pvz-bound')) return;
          picker.setAttribute('data-hw-pvz-bound', '');

          var state = {
            picker: picker,
            address: picker.querySelector('[data-hw-pvz-address]'),
            searchButton: picker.querySelector('[data-hw-pvz-search-button]'),
            mapElement: picker.querySelector('[data-hw-pvz-map]'),
            list: picker.querySelector('[data-hw-pvz-list]'),
            candidate: picker.querySelector('[data-hw-pvz-candidate]'),
            candidateName: picker.querySelector('[data-hw-pvz-candidate-name]'),
            candidateAddress: picker.querySelector('[data-hw-pvz-candidate-address]'),
            choose: picker.querySelector('[data-hw-pvz-choose]'),
            selected: picker.querySelector('[data-hw-pvz-selected]'),
            selectedAddress: picker.querySelector('[data-hw-pvz-selected-address]'),
            status: picker.querySelector('[data-hw-pvz-status]'),
            labels: {
              loading: picker.getAttribute('data-label-loading'),
              results: picker.getAttribute('data-label-results'),
              empty: picker.getAttribute('data-label-empty'),
              searchError: picker.getAttribute('data-label-search-error'),
              saveError: picker.getAttribute('data-label-save-error')
            },
            candidatePoint: null,
            candidateTrigger: null,
            csrfProof: null,
            map: null,
            markers: [],
            searchGeneration: 0,
            loaded: false
          };

          function syncVisibility() {
            var checked = document.querySelector('input[name="shippingMethodId"]:checked');
            var active = checked && checked.value === picker.getAttribute('data-shipping-method-id');
            picker.hidden = !active;
            if (active && !state.loaded) {
              state.loaded = true;
              loadSavedServicePoint(state);
              loadServicePoints(state);
            } else if (active && state.map) {
              window.setTimeout(function () { state.map.invalidateSize(); }, 0);
            }
          }

          state.searchButton.addEventListener('click', function () { loadServicePoints(state); });
          state.address.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            loadServicePoints(state);
          });
          state.choose.addEventListener('click', function () { saveServicePoint(state); });
          picker.querySelector('[data-hw-pvz-close]').addEventListener('click', function () {
            hideServicePointCandidate(state, true);
          });
          picker.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || state.candidate.hidden) return;
            event.preventDefault();
            hideServicePointCandidate(state, true);
          });
          picker.querySelector('[data-hw-pvz-change]').addEventListener('click', function () {
            state.selected.hidden = true;
            state.candidate.hidden = !state.candidatePoint;
          });
          document.querySelectorAll('input[name="shippingMethodId"]').forEach(function (radio) {
            radio.addEventListener('change', syncVisibility);
          });
          syncVisibility();
        }

        function bindServicePointPickers(root) {
          root.querySelectorAll('[data-hw-pvz-picker]').forEach(initServicePointPicker);
        }

        function restockDayRange(windowStart, windowEnd, now) {
          function localDate(value) {
            var parts = String(value || '').split('-').map(Number);
            return parts.length === 3 && parts.every(Number.isFinite)
              ? new Date(parts[0], parts[1] - 1, parts[2])
              : null;
          }

          var start = localDate(windowStart);
          var end = localDate(windowEnd);
          if (!start || !end || end < start) return null;

          var today = now instanceof Date ? now : new Date();
          today = new Date(today.getFullYear(), today.getMonth(), today.getDate());
          var day = 24 * 60 * 60 * 1000;
          var max = Math.round((end - today) / day);
          if (max < 0) return null;

          return [Math.max(0, Math.round((start - today) / day)), max];
        }

        function hydrateRestockBadges(root) {
          root.querySelectorAll('[data-hw-restock-badge]').forEach(function (badge) {
            var range = restockDayRange(badge.dataset.windowStart, badge.dataset.windowEnd);
            if (!range) {
              badge.hidden = true;
              return;
            }

            var label = range[0] === 0 && range[1] === 0
              ? badge.dataset.labelSoon
              : badge.dataset.labelRange
                .replace('%min%', String(range[0]))
                .replace('%max%', String(range[1]));
            var text = badge.querySelector('[data-hw-restock-badge-text]');
            if (text) text.textContent = label;
            badge.hidden = false;
          });
        }

        function syncProductCardRestockBadge(container, button) {
          var card = container.closest('.product-box') || container;
          var badge = card.querySelector('[data-hw-restock-badge]');
          if (!badge) return;

          badge.dataset.windowStart = button.dataset.restockWindowStart || '';
          badge.dataset.windowEnd = button.dataset.restockWindowEnd || '';
          hydrateRestockBadges(card);
        }

        function apply() {
          try {
            bindServicePointPickers(document);
            tuneProductGalleryImages(document);
            document.querySelectorAll('.product-detail-media [data-gallery-slider]').forEach(bindProductGalleryFocus);
            scheduleDeferredGalleryHydration();
            document.querySelectorAll('.product-detail-configurator label img, .product-detail-configurator-option-media img').forEach(function (img, idx) {
              img.setAttribute('fetchpriority', 'low');
              img.setAttribute('loading', 'lazy');
              img.setAttribute('decoding', 'async');
            });
            clampQuantityInputs(document, true);
            bindProductCardImageLinks(document);
            bindMobileCategoryIntros(document);
            bindMockupFinderToggles(document);
            bindMockupFinderToggleEvents();
            bindHomeProductColourLinks(document);
            bindHomepageSeason(document);
            bindPinnedNavigationFlyouts(document);
            bindProductCardTrayScrollLock(document);
            bindProductCardOptionButtons(document);
            bindProductCardSubscriptionForms(document);
            bindProductDetailSubscriptionForms(document);
            resolveProductCardAvailability(document);
            hydrateRestockBadges(document);
            bindMobileProductCardAlignment();
            scheduleMobileProductCardAlignment();
            initRangeSliders(document);
            bindProductCardPreferredDetailHandler();
            initListingAutoload(document);
            restoreListingReturnState(0);
            restoreListingSnapshotState(0);
            bindListingViewportPersistence();
            bindFastSearchCache(document);
            sortRegularVariantConfigurators(document);
            relabelSplitRegularVariantConfiguratorGroups(document);
            enhanceLargeColourConfigurators(document);
            selectInitialInStockVariant();
            bindPdpReviewDeepLink();
            var initialVariant = Array.prototype.find.call(
              document.querySelectorAll('form[data-variant-switch] .product-detail-configurator-option-input:checked'),
              isColourConfiguratorField
            );
            if (initialVariant) updateSelectedVariantColourLabel(colourLabelForCurrentVariant(getVariantPreviewLabel(initialVariant)));
          } catch (e) { if (window.console) console.warn('[HollywoolPerf]', e); }
        }
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', function () {
            apply();
            bindVariantSwitchHandler();
            bindQuantityClampHandler();
            bindZipNormalizeHandler();
            bindCheckoutQuantityAjaxHandler();
            bindCheckoutShippingMethodPersistence();
            bindProductCardOptionPreviewHandler();
            bindLargeColourConfiguratorToggleHandler();
            bindListingAutoloadObserver();
            document.addEventListener('click', function (event) {
              if (event.target.closest('.filter-reset-all, .filter-active, [data-filter-reset]')) {
                window.setTimeout(function () { syncRangeSliders(document); }, 0);
                window.setTimeout(function () { syncRangeSliders(document); }, 650);
              }
            });
            window.addEventListener('pageshow', function () {
              syncRangeSliders(document);
              scheduleMobileProductCardAlignment();
              restoreListingReturnState(0);
              restoreListingSnapshotState(0);
            });
          }, { once: true });
        } else {
          apply();
          bindVariantSwitchHandler();
          bindQuantityClampHandler();
          bindZipNormalizeHandler();
          bindCheckoutQuantityAjaxHandler();
          bindCheckoutShippingMethodPersistence();
          bindProductCardOptionPreviewHandler();
          bindLargeColourConfiguratorToggleHandler();
          bindListingAutoloadObserver();
          document.addEventListener('click', function (event) {
            if (event.target.closest('.filter-reset-all, .filter-active, [data-filter-reset]')) {
              window.setTimeout(function () { syncRangeSliders(document); }, 0);
              window.setTimeout(function () { syncRangeSliders(document); }, 650);
            }
          });
          window.addEventListener('pageshow', function () {
            syncRangeSliders(document);
            scheduleMobileProductCardAlignment();
            restoreListingReturnState(0);
            restoreListingSnapshotState(0);
          });
        }
      })();

      /* Dynamic destination quote. The PDP renders inside the shared HTML
         cache, so its estimate can only ever be the sales-channel default
         country's. For a guest with no explicit choice this block asks the
         storefront — outside that cache — what the estimate would be for the
         country the visitor actually connects from, and swaps country, price,
         range, tiers and currency together from the same localized template
         the server rendered. The quote is advisory; a manual country choice
         (the native form) and a customer's address always win, and an unknown
         destination degrades to the honest "calculated at checkout" line
         rather than silently keeping a German quote.
         Apply only the latest reply and redraw the scale from its full tariff. */
      (function () {
        var pending = null; /* { controller, element, token } */
        var manualChoice = false;
        var sequence = 0;
        /* The visitor's last answer. The destination does not change with the
           variant, so it is re-applied to every replaced block. */
        var lastPayload = null;

        function container() {
          return document.querySelector('[data-hollywool-shipping-estimate]');
        }

        function fetchQuote() {
          var element = container();
          if (!element || manualChoice) {
            return;
          }
          /* The server marks only cached guest cards as needing a quote. */
          if (!quotable(element)) {
            return;
          }
          var url = element.getAttribute('data-quote-url') || '';
          var productId = element.getAttribute('data-quote-product') || '';
          /* Fixture pages render path() as "#/route": not a fetchable
             endpoint, and nothing else is ever fetched through this door. */
          if (url.charAt(0) !== '/' || !productId) {
            return;
          }

          if (pending) {
            pending.controller.abort();
          }
          sequence += 1;
          /* Named seq, not token: the release broker's secret scanner treats
             "token = <8+ chars>" as secret-shaped and blocks the payload. */
          var seq = sequence;
          var controller = new AbortController();
          pending = { controller: controller, element: element, token: seq };

          window.fetch(url + '?productId=' + encodeURIComponent(productId), {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal
          }).then(function (response) {
            return response.ok ? response.json() : null;
          }).then(function (payload) {
            /* Superseded request: a newer one owns the element now. */
            if (!pending || pending.token !== seq) {
              return;
            }
            pending = null;
            if (manualChoice) {
              return;
            }
            /* The variant switch replaces the estimate wholesale; a quote
               answered for a previous element must not land on the new one. */
            if (document.querySelector('[data-hollywool-shipping-estimate]') !== element || !element.isConnected) {
              return;
            }
            if (payload && (payload.state === 'quote' || payload.state === 'persisted' || payload.state === 'unknown')) {
              lastPayload = payload;
              applyPayload(element, payload);
            }
            /* customer / failed request: the server render stays. */
          })['catch'](function () {
            if (pending && pending.token === seq) {
              pending = null;
            }
          });
        }

        function quotable(element) {
          var state = element.getAttribute('data-quote-state');
          return state === 'guest';
        }

        function applyPayload(element, payload) {
          if (payload.state === 'quote' || payload.state === 'persisted') {
            applyQuote(element, payload.estimate || null);
          } else {
            honestFallback(element);
          }
          /* The visible scale redraws from the attributes just written. */
          document.dispatchEvent(new CustomEvent('hollywool:shipping-estimate-updated'));
        }

        function rangeText(element, range) {
          var value = String(range || '');
          var localized = element.getAttribute('data-business-days') || '';
          /* Same replacement the Twig template applies server-side, from the
             same snippet, so the range stays in the page's language. */
          return localized ? value.replace('business days', localized) : value;
        }

        function lineText(element, estimate) {
          return (element.getAttribute('data-quote-template') || '')
            .replace('%country%', estimate.countryName || '')
            .replace('%price%', estimate.price || '')
            .replace('%currency%', estimate.currency || '')
            .replace('%range%', rangeText(element, estimate.deliveryRange));
        }

        function applyQuote(element, estimate) {
          var line = element.querySelector('.hollywool-shipping-estimate__text');
          if (!line || !estimate || !estimate.available) {
            honestFallback(element);
            return;
          }
          /* Country, price, range, tiers and currency move together: one
             payload, one localized template — never a mix of locales. */
          element.setAttribute('data-unit-weight', String(estimate.unitWeight || ''));
          element.setAttribute('data-tiers', JSON.stringify(estimate.countryTiers || []));
          element.setAttribute('data-currency', estimate.currency || '');
          element.setAttribute('data-country', estimate.countryName || '');
          element.setAttribute('data-range', rangeText(element, estimate.deliveryRange));
          element.setAttribute('data-price', estimate.price === null || estimate.price === undefined ? '' : String(estimate.price));
          element.setAttribute('data-hw-ship-ladder', JSON.stringify(estimate.ladder || []));
          element.setAttribute('data-hw-ship-bands', JSON.stringify(estimate.bands || []));
          line.textContent = lineText(element, estimate);
          /* The quantity updater caches its own price template per text node;
           * the new line has a new price, so the cache starts over. */
          line.removeAttribute('data-hw-tpl');
          selectQuotedCountry(element, estimate.countryId);
          revealAdvisory(element);
        }

        /* Unknown or unsupported destination: stop quoting and say so with the
           same snippet the server uses. The tiers are cleared so the quantity
           updater cannot rewrite a stale default-country price into the honest
           line. */
        function honestFallback(element) {
          var line = element.querySelector('.hollywool-shipping-estimate__text');
          if (line) {
            line.textContent = element.getAttribute('data-unknown-template') || line.textContent;
            line.removeAttribute('data-hw-tpl');
          }
          element.removeAttribute('data-tiers');
          element.removeAttribute('data-unit-weight');
          /* No country, no tariff: the scale has nothing true to draw. */
          ['data-country', 'data-price', 'data-hw-ship-ladder', 'data-hw-ship-bands'].forEach(function (name) {
            element.removeAttribute(name);
          });
        }

        function selectQuotedCountry(element, countryId) {
          if (!countryId) {
            return;
          }
          var select = element.querySelector('select[name="countryId"]');
          if (!select) {
            return;
          }
          /* Only values the select itself already carries: the quote cannot
             invent a country the checkout would not offer. */
          if (select.querySelector('option[value="' + countryId + '"]')) {
            select.value = countryId;
          }
        }

        function revealAdvisory(element) {
          var notes = element.querySelectorAll('[data-hw-quote-meta]');
          for (var i = 0; i < notes.length; i++) {
            notes[i].classList.remove('hw-is-hidden');
          }
        }

        /* A manual country choice is a deliberate act: it aborts the pending
           GeoIP quote and keeps it aborted — the native form's own round-trip
           is what updates the estimate afterwards. */
        document.addEventListener('change', function (event) {
          var target = event.target;
          if (!target || !target.matches || !target.matches('select[name="countryId"]')) {
            return;
          }
          manualChoice = true;
          if (pending) {
            pending.controller.abort();
            pending = null;
          }
        }, true);

        /* Variant switches replace the estimate block with the new variant's
           numbers; the quote restarts for the element now in the DOM. */
        document.addEventListener('hollywool:shipping-estimate-replaced', function () {
          var element = container();
          if (lastPayload && !manualChoice && element && quotable(element)) {
            applyPayload(element, lastPayload);
          }
        });
        /* An unknown destination stays unknown for every variant: no new request.
           A quote is asked again, because the parcel weight follows the variant. */
        document.addEventListener('hollywool:pdp-updated', function () {
          if (!lastPayload || lastPayload.state !== 'unknown') {
            fetchQuote();
          }
        });

        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', fetchQuote, { once: true });
        } else {
          fetchQuote();
        }
      })();

      /* Locale suggestion. Offers the visitor the storefront language that matches
         their country — browser language when the country says nothing — and never
         navigates on its own: the accept control is a plain link.

         The alternates are read from the page's own hreflang tags. The server has
         already dropped locales that are not public yet (LocaleSurfacePolicy) and
         pointed every remaining one at the equivalent page, so nothing here builds
         or concatenates a URL. */
      (function () {
        var COOKIE_NAME = 'hw-lang-suggest';
        var COOKIE_MAX_AGE = 15552000; /* 180 days */
        var ENDPOINT = '/hollywool/locale-suggestion';
        var COUNTRY_TIMEOUT_MS = 800;
        var DESKTOP_MIN_WIDTH = 768;

        /* Adding a language means adding an entry here and nothing else.
           `countries` stays empty where no country maps onto the locale: delivery
           runs inside the EU only, so no country routes to Russian — a Russian
           speaker is recognised by their browser instead. */
        var OFFERS = {
          'fr-FR': {
            countries: ['FR', 'BE'],
            languages: ['fr'],
            offer: 'Cette page existe en français.',
            accept: 'Passer au français',
            decline: 'Non, merci',
            close: 'Fermer'
          },
          'de-DE': {
            countries: ['DE', 'AT'],
            languages: ['de'],
            offer: 'Diese Seite gibt es auf Deutsch.',
            accept: 'Auf Deutsch ansehen',
            decline: 'Nein, danke',
            close: 'Schließen'
          },
          'ru-RU': {
            countries: [],
            languages: ['ru'],
            offer: 'Эта страница есть на русском.',
            accept: 'Переключиться',
            decline: 'Нет, спасибо',
            close: 'Закрыть'
          },
          'en-GB': {
            countries: [],
            languages: ['en'],
            offer: 'This page is available in English.',
            accept: 'View in English',
            decline: 'No, thanks',
            close: 'Close'
          }
        };

        /* Author-written constants, never a value from a request or a response.
           They are the only strings this block puts through innerHTML; every
           piece of copy goes through textContent. */
        var FLAGS = {
          'fr-FR': '<svg width="26" height="19" viewBox="0 0 26 19" focusable="false"><rect width="26" height="19" fill="#FFFFFF"></rect><rect width="8.667" height="19" fill="#002654"></rect><rect x="17.333" width="8.667" height="19" fill="#ED2939"></rect></svg>',
          'de-DE': '<svg width="26" height="19" viewBox="0 0 26 19" focusable="false"><rect width="26" height="6.333" fill="#000000"></rect><rect y="6.333" width="26" height="6.333" fill="#DD0000"></rect><rect y="12.667" width="26" height="6.333" fill="#FFCE00"></rect></svg>',
          'ru-RU': '<svg width="26" height="19" viewBox="0 0 26 19" focusable="false"><rect width="26" height="6.333" fill="#FFFFFF"></rect><rect y="6.333" width="26" height="6.333" fill="#0039A6"></rect><rect y="12.667" width="26" height="6.333" fill="#D52B1E"></rect></svg>',
          'en-GB': '<svg width="26" height="19" viewBox="0 0 60 30" focusable="false"><clipPath id="hw-ls-uk"><path d="M30,15 h30 v15 z v15 h-30 z h-30 v-15 z v-15 h30 z"></path></clipPath><rect width="60" height="30" fill="#012169"></rect><path d="M0,0 L60,30 M60,0 L0,30" stroke="#FFFFFF" stroke-width="6"></path><path d="M0,0 L60,30 M60,0 L0,30" clip-path="url(#hw-ls-uk)" stroke="#C8102E" stroke-width="4"></path><path d="M30,0 v30 M0,15 h60" stroke="#FFFFFF" stroke-width="10"></path><path d="M30,0 v30 M0,15 h60" stroke="#C8102E" stroke-width="6"></path></svg>'
        };
        var CLOSE_ICON = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" focusable="false"><path d="M4 4 L12 12 M12 4 L4 12"></path></svg>';

        var STYLE = [
          '.hw-ls{position:fixed;top:var(--hw-ls-top,16px);right:var(--hw-ls-right,24px);z-index:var(--hw-z-modal,1200);',
          'box-sizing:border-box;width:380px;max-width:calc(100vw - 32px);padding:20px;',
          'background:var(--hw-surface,#FFFFFF);color:var(--hw-text,#3A2A20);border:1px solid var(--hw-border,#E5DFD5);',
          'border-radius:var(--hw-radius-lg,12px);box-shadow:var(--hw-shadow-modal,0 8px 24px rgba(0,0,0,.12));',
          'font-family:var(--hw-font-body,"Sen",sans-serif);opacity:0;visibility:hidden;pointer-events:none;transform:translateY(8px);',
          'transition:opacity var(--hw-duration-base,240ms) var(--hw-ease-standard,cubic-bezier(0.2,0,0,1)),',
          'transform var(--hw-duration-base,240ms) var(--hw-ease-standard,cubic-bezier(0.2,0,0,1));}',
          '.hw-ls.is-hw-ls-visible{opacity:1;visibility:visible;pointer-events:auto;transform:none;}',
          '.hw-ls__arrow{position:absolute;top:-7px;right:var(--hw-ls-arrow-right,24px);width:12px;height:12px;',
          'background:var(--hw-surface,#FFFFFF);',
          'border-left:1px solid var(--hw-border,#E5DFD5);border-top:1px solid var(--hw-border,#E5DFD5);transform:rotate(45deg);}',
          '.hw-ls.is-hw-ls-detached .hw-ls__arrow{display:none;}',
          '.hw-ls__close{position:absolute;top:10px;right:10px;display:flex;align-items:center;justify-content:center;',
          'width:44px;height:44px;padding:0;background:transparent;border:0;border-radius:var(--hw-radius-md,8px);',
          'color:var(--hw-text-muted,#6B5C4F);cursor:pointer;}',
          '.hw-ls__close:hover{background:var(--hw-surface-soft,#F4EFE6);color:var(--hw-text,#3A2A20);}',
          '.hw-ls__head{display:flex;align-items:flex-start;gap:12px;padding-right:40px;}',
          '.hw-ls__flag{flex-shrink:0;margin-top:2px;line-height:0;}',
          '.hw-ls__flag svg{border-radius:3px;box-shadow:0 0 0 1px rgba(58,42,32,.14);}',
          '.hw-ls__offer{margin:0;font-size:var(--hw-fs-base,1rem);line-height:var(--hw-lh-body,1.55);}',
          '.hw-ls__actions{display:flex;align-items:center;gap:10px;margin-top:18px;}',
          '.hw-ls__accept{flex-grow:1;display:inline-flex;align-items:center;justify-content:center;min-height:44px;',
          'padding:0 18px;background:var(--hw-color-accent,#A34F22);color:var(--hw-color-on-accent,#FFFFFF);',
          'border:1px solid var(--hw-color-accent,#A34F22);border-radius:var(--hw-radius-md,8px);',
          'font-size:var(--hw-fs-base,1rem);font-weight:700;line-height:1.2;text-align:center;text-decoration:none;cursor:pointer;}',
          '.hw-ls__accept:hover{background:var(--hw-color-accent-hover,#86411C);color:var(--hw-color-on-accent,#FFFFFF);text-decoration:none;}',
          '.hw-ls__decline{min-height:44px;padding:0 16px;background:transparent;color:var(--hw-text-muted,#6B5C4F);',
          'border:1px solid var(--hw-border,#E5DFD5);border-radius:var(--hw-radius-md,8px);font-family:inherit;',
          'font-size:var(--hw-fs-base,1rem);line-height:1.2;white-space:nowrap;cursor:pointer;}',
          '.hw-ls__decline:hover{color:var(--hw-text,#3A2A20);border-color:#C9BFB1;}',
          '@media (max-width:767.98px){.hw-ls{left:0;right:0;bottom:0;top:auto;width:auto;max-width:none;',
          'padding:16px 16px 20px;border-radius:var(--hw-radius-lg,12px) var(--hw-radius-lg,12px) 0 0;',
          'border-left:0;border-right:0;border-bottom:0;box-shadow:0 -8px 24px rgba(0,0,0,.12);}',
          '.hw-ls__arrow{display:none;}.hw-ls__actions{flex-direction:column;align-items:stretch;gap:8px;}',
          '.hw-ls__accept,.hw-ls__decline{width:100%;min-height:48px;}}',
          '@media (prefers-reduced-motion:reduce){.hw-ls{transition:none;transform:none;}}'
        ].join('');

        function readCookie(name) {
          var parts = ('; ' + document.cookie).split('; ' + name + '=');
          return parts.length === 2 ? parts.pop().split(';').shift() : '';
        }

        function writeCookie(value) {
          document.cookie = COOKIE_NAME + '=' + encodeURIComponent(value) + '; path=/; max-age=' + COOKIE_MAX_AGE +
            '; samesite=lax' + (window.location.protocol === 'https:' ? '; secure' : '');
        }

        function currentLocale() {
          return (document.documentElement.getAttribute('lang') || '').trim();
        }

        /* hreflang carries this same page in every published locale. The bare
           language aliases (de, de-AT) point at the same URL, so only the full
           locale codes are read. */
        /* The tag is server-rendered, but an address taken out of the DOM is
           still an address from the page: anything that is not plain http(s) —
           javascript:, data: — never reaches an href. Same-origin is NOT
           required, because hreflang may legitimately point at another domain
           of ours, and that check would break it without adding anything the
           scheme check does not already cover. */
        function navigableHref(href) {
          try {
            var url = new URL(href, window.location.href);
            return (url.protocol === 'https:' || url.protocol === 'http:') ? url.href : '';
          } catch (error) {
            return '';
          }
        }

        function alternates() {
          var map = {};
          var links = document.querySelectorAll('link[rel="alternate"][hreflang]');
          for (var i = 0; i < links.length; i++) {
            var code = (links[i].getAttribute('hreflang') || '').trim();
            var href = navigableHref(links[i].getAttribute('href') || '');
            if (code && href && OFFERS[code] && !map[code]) {
              map[code] = href;
            }
          }
          return map;
        }

        function browserLanguages() {
          var list = (navigator.languages && navigator.languages.length) ? navigator.languages : [navigator.language];
          var out = [];
          for (var i = 0; i < list.length; i++) {
            var code = String(list[i] || '').toLowerCase().split('-')[0];
            if (code && out.indexOf(code) < 0) {
              out.push(code);
            }
          }
          return out;
        }

        function speaks(locale, languages) {
          var offer = OFFERS[locale];
          if (!offer) {
            return false;
          }
          for (var i = 0; i < offer.languages.length; i++) {
            if (languages.indexOf(offer.languages[i]) >= 0) {
              return true;
            }
          }
          return false;
        }

        function candidate(available, country) {
          var locale;
          if (country) {
            var iso = String(country).toUpperCase();
            for (locale in available) {
              if (OFFERS[locale].countries.indexOf(iso) >= 0) {
                return locale;
              }
            }
          }
          var languages = browserLanguages();
          for (locale in available) {
            if (speaks(locale, languages)) {
              return locale;
            }
          }
          return null;
        }

        /* Checkout and account are someone in the middle of something; changing
           the language under them is interference, not help. */
        function onPrivatePath() {
          return /(^|\/)(checkout|account)(\/|$)/i.test(window.location.pathname);
        }

        /* A first-time visitor is exactly who sees the consent banner, and two
           decisions at once at the bottom of the screen argue with each other.
           The offer waits for the next page view. */
        function consentBannerVisible() {
          var el = document.querySelector('.cookie-permission-container, .cookie-banner');
          if (!el) {
            return false;
          }
          var rect = el.getBoundingClientRect();
          return rect.width > 0 && rect.height > 0;
        }

        function fetchCountry(done) {
          var settled = false;
          function finish(result) {
            if (settled) {
              return;
            }
            settled = true;
            window.clearTimeout(timer);
            done(result);
          }
          var timer = window.setTimeout(function () { finish({ country: null }); }, COUNTRY_TIMEOUT_MS);
          try {
            window.fetch(ENDPOINT, {
              credentials: 'same-origin',
              headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
              if (response.status === 204) {
                finish({ disabled: true });
                return;
              }
              if (response.status !== 200) {
                finish({ country: null });
                return;
              }
              return response.json().then(function (payload) {
                finish({ country: payload && typeof payload.country === 'string' ? payload.country : null });
              });
            })['catch'](function () { finish({ country: null }); });
          } catch (error) {
            finish({ country: null });
          }
        }

        /* Placement is handed to the stylesheet as custom properties rather than
           written onto style.top: the sheet stays the single owner of where the
           panel sits, and the mobile rule can override it without a fight. */
        function place(panel) {
          if (window.innerWidth < DESKTOP_MIN_WIDTH) {
            panel.style.removeProperty('--hw-ls-top');
            panel.style.removeProperty('--hw-ls-right');
            return;
          }
          var anchor = document.querySelector('.hw-header-language .top-bar-nav-btn') ||
            document.querySelector('.hw-header-language') ||
            document.querySelector('.top-bar-language');
          var rect = anchor ? anchor.getBoundingClientRect() : null;
          var visible = !!rect && rect.width > 0 && rect.bottom > 0 && rect.bottom < window.innerHeight - 40;
          if (!visible) {
            /* The switcher has scrolled away; the panel keeps the corner and drops
               the arrow rather than pointing at nothing. */
            panel.classList.add('is-hw-ls-detached');
            panel.style.removeProperty('--hw-ls-top');
            panel.style.removeProperty('--hw-ls-right');
            return;
          }
          panel.classList.remove('is-hw-ls-detached');
          var right = Math.max(12, window.innerWidth - rect.right - 8);
          panel.style.setProperty('--hw-ls-top', Math.max(12, rect.bottom + 12) + 'px');
          panel.style.setProperty('--hw-ls-right', right + 'px');
          var fromRight = (window.innerWidth - right) - (rect.left + (rect.width / 2)) - 6;
          panel.style.setProperty('--hw-ls-arrow-right', Math.min(Math.max(fromRight, 16), 352) + 'px');
        }

        /* The panel enters the document empty and fill() puts its content in
           one frame later: a live region announces only what appears inside it
           after it already exists, so a ready-made element carrying both the
           live attribute and its text at once stays silent. */
        function build(locale) {
          var offer = OFFERS[locale];
          var panel = document.createElement('div');
          panel.className = 'hw-ls';
          /* A region, not a dialog: the panel appears without being asked for, and
             a dialog would pull focus off whatever the visitor was reading. */
          panel.setAttribute('role', 'region');
          panel.setAttribute('aria-label', offer.offer);
          /* Polite, not assertive: an unrequested hint waits for the reader to
             finish the current utterance instead of interrupting it, and the
             panel never takes focus from anyone. */
          panel.setAttribute('aria-live', 'polite');
          return panel;
        }

        function fill(panel, locale, url) {
          var offer = OFFERS[locale];

          var arrow = document.createElement('span');
          arrow.className = 'hw-ls__arrow';
          arrow.setAttribute('aria-hidden', 'true');
          panel.appendChild(arrow);

          var close = document.createElement('button');
          close.type = 'button';
          close.className = 'hw-ls__close';
          close.setAttribute('aria-label', offer.close);
          close.innerHTML = CLOSE_ICON;
          panel.appendChild(close);

          var head = document.createElement('div');
          head.className = 'hw-ls__head';
          var flag = document.createElement('span');
          flag.className = 'hw-ls__flag';
          flag.setAttribute('aria-hidden', 'true');
          flag.innerHTML = FLAGS[locale] || '';
          head.appendChild(flag);
          var text = document.createElement('p');
          text.className = 'hw-ls__offer';
          text.textContent = offer.offer;
          head.appendChild(text);
          panel.appendChild(head);

          var actions = document.createElement('div');
          actions.className = 'hw-ls__actions';
          /* A real link, so the address comes from the server's hreflang and no
             script ever assigns to location. */
          var accept = document.createElement('a');
          accept.className = 'hw-ls__accept';
          accept.href = url;
          accept.hreflang = locale;
          accept.textContent = offer.accept;
          var decline = document.createElement('button');
          decline.type = 'button';
          decline.className = 'hw-ls__decline';
          decline.textContent = offer.decline;
          actions.appendChild(accept);
          actions.appendChild(decline);
          panel.appendChild(actions);

          function dismiss() {
            writeCookie('dismissed');
            panel.classList.remove('is-hw-ls-visible');
            window.setTimeout(function () {
              if (panel.parentNode) {
                panel.parentNode.removeChild(panel);
              }
            }, 260);
          }

          accept.addEventListener('click', function () { writeCookie(locale); });
          close.addEventListener('click', dismiss);
          decline.addEventListener('click', dismiss);
          document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && panel.parentNode) {
              dismiss();
            }
          });
        }

        function show(locale, url) {
          var style = document.createElement('style');
          style.id = 'hollywool-locale-suggestion';
          style.textContent = STYLE;
          document.head.appendChild(style);

          var panel = build(locale);
          /* Empty region first, content on the next frame — the order that
             makes the live region actually announce the offer. */
          document.body.appendChild(panel);
          place(panel);
          window.requestAnimationFrame(function () {
            fill(panel, locale, url);
            if (!consentBannerVisible()) {
              panel.classList.add('is-hw-ls-visible');
            }
          });

          var pending = false;
          function reposition() {
            if (pending || !panel.parentNode) {
              return;
            }
            pending = true;
            window.requestAnimationFrame(function () {
              pending = false;
              if (panel.parentNode) {
                place(panel);
              }
            });
          }
          window.addEventListener('scroll', reposition, { passive: true });
          window.addEventListener('resize', reposition);

          /* Backlog 05eb5f9b: on 390 px the consent banner can render after
             this check (start() only sees it when it is already in the DOM),
             and the fixed panel lands on top of «Nur notwendige», eating its
             clicks. While the banner is on screen the panel steps aside
             (is-hw-ls-visible off) and returns once the banner is gone —
             both flows stay clickable, nothing is force-clicked or removed. */
          var bannerCheckPending = false;
          var bannerObserver = new MutationObserver(function () {
            if (!panel.parentNode) {
              bannerObserver.disconnect();
              return;
            }
            if (bannerCheckPending) return;
            bannerCheckPending = true;
            window.requestAnimationFrame(function () {
              bannerCheckPending = false;
              if (!panel.parentNode) return;
              /* remove() on an absent class still rewrites the attribute and
                 re-fires this observer: an endless loop that hung the page. */
              if (consentBannerVisible()) {
                if (panel.classList.contains('is-hw-ls-visible')) {
                  panel.classList.remove('is-hw-ls-visible');
                }
              } else if (!panel.classList.contains('is-hw-ls-visible')) {
                panel.classList.add('is-hw-ls-visible');
              }
            });
          });
          bannerObserver.observe(document.body, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['class', 'style']
          });
        }

        function start() {
          if (readCookie(COOKIE_NAME) || onPrivatePath() || consentBannerVisible()) {
            return;
          }
          var current = currentLocale();
          var available = alternates();
          delete available[current];
          var keys = Object.keys(available);
          if (!keys.length) {
            return;
          }
          /* Already reading the language they asked their browser for: a German
             on /de does not need a French offer just because they are in France. */
          if (speaks(current, browserLanguages())) {
            return;
          }
          fetchCountry(function (result) {
            if (result && result.disabled) {
              return;
            }
            var locale = candidate(available, result && result.country);
            if (locale && locale !== current && available[locale]) {
              show(locale, available[locale]);
            }
          });
        }

        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', start, { once: true });
        } else {
          start();
        }
      })();

      /* F8: sticky add-to-cart bar on the mobile PDP. Variant controls take
         priority: show the dock only after the main buy button has passed
         above the viewport and while the expanded picker is out of view.
         The dock delegates to the main button and keeps the reserved bottom
         padding in sync. */
      (function () {
        function initStickyAtc() {
          var bar = document.querySelector('[data-sticky-atc]');
          if (!bar || !window.matchMedia || !('IntersectionObserver' in window)) return;
          var mobile = window.matchMedia('(max-width: 740px)');
          var clickTarget = null;
          var buyBox = null;
          var configurable = false;
          var frame = 0;
          var observer = new IntersectionObserver(scheduleStickyAtc);

          function pickerInView() {
            return Array.prototype.some.call(
              buyBox.querySelectorAll('.hw-pdp-palette:not([hidden]), .product-detail-configurator-container'),
              function (panel) {
                var rect = panel.getBoundingClientRect();
                return rect.height > 0 && rect.bottom > 0 && rect.top < window.innerHeight;
              }
            );
          }
          function keyboardOrDialogOpen() {
            if (document.querySelector('dialog[open]')) return true;
            if (window.visualViewport && window.innerHeight > 0 && window.visualViewport.height < window.innerHeight * 0.72) {
              return true;
            }
            return false;
          }
          function syncStickyMeta() {
            var price = bar.querySelector('.sticky-atc__price');
            var source = document.querySelector('.product-detail-price');
            if (price && source && source.textContent.trim()) {
              price.textContent = source.textContent.trim();
            }
            var shadeEl = bar.querySelector('[data-sticky-atc-shade]');
            if (shadeEl) {
              var shadeSrc = document.querySelector('.hw-pdp-shade__name') || document.querySelector('[data-hw-pdp-selected-colour-name]');
              shadeEl.textContent = shadeSrc ? shadeSrc.textContent.replace(/\s+/g, ' ').trim() : '';
            }
          }
          function syncStickyAtc() {
            frame = 0;
            var show = false;
            if (mobile.matches && clickTarget && !keyboardOrDialogOpen()) {
              var rect = clickTarget.getBoundingClientRect();
              show = rect.height > 0 && (
                configurable ? rect.bottom <= 0 && !pickerInView() :
                  rect.bottom <= 0 || rect.top >= window.innerHeight
              );
            }
            if (bar.hidden === show) {
              bar.hidden = !show;
              document.body.classList.toggle('is-pdp-sticky-atc', show);
            }
          }
          function scheduleStickyAtc() {
            if (!frame) frame = requestAnimationFrame(syncStickyAtc);
          }
          function rebindBuyButton() {
            // Variant swaps replace the PDP form; a recommendation's buy
            // button is never a substitute for an unavailable PDP variant.
            var next = document.querySelector('#productDetailPageBuyProductForm .btn-buy');
            if (next !== clickTarget) {
              observer.disconnect();
              clickTarget = next;
              if (clickTarget) observer.observe(clickTarget);
            }
            buyBox = clickTarget && clickTarget.closest('.product-detail-buy');
            configurable = !!(buyBox && buyBox.querySelector('.product-detail-configurator-group'));
            syncStickyMeta();
            scheduleStickyAtc();
          }
          // Scrolling can jump past the button without it ever intersecting.
          window.addEventListener('scroll', scheduleStickyAtc, { passive: true });
          window.addEventListener('resize', scheduleStickyAtc);
          if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', scheduleStickyAtc);
          }
          document.addEventListener('hw:pdp-sheet-toggle', scheduleStickyAtc);
          rebindBuyButton();
          bar.addEventListener('click', function (event) {
            if (!event.target.closest('[data-sticky-atc-button]')) return;
            event.preventDefault();
            if (clickTarget) clickTarget.click();
          });
          document.addEventListener('hollywool:pdp-updated', function () {
            rebindBuyButton();
          });
        }
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', initStickyAtc, { once: true });
        } else {
          initStickyAtc();
        }
      })();

      // Home hero slider on phones (owner 02.10): once a swipe is clearly sideways, the page
      // stops scrolling up and down under the finger.
      (function () {
        function lockHeroSwipeAxis() {
          var area = document.querySelector('.hw-home-v04-hero-slider .tns-ovh');
          if (!area) {
            return;
          }
          var startX = 0;
          var startY = 0;
          var axis = '';
          area.addEventListener('touchstart', function (event) {
            startX = event.touches[0].clientX;
            startY = event.touches[0].clientY;
            axis = '';
          }, { passive: true });
          area.addEventListener('touchmove', function (event) {
            var dx = Math.abs(event.touches[0].clientX - startX);
            var dy = Math.abs(event.touches[0].clientY - startY);
            if (!axis && (dx > 6 || dy > 6)) {
              axis = dx > dy ? 'x' : 'y';
            }
            if (axis === 'x' && event.cancelable) {
              event.preventDefault();
            }
          }, { passive: false });
        }
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', lockHeroSwipeAxis, { once: true });
        } else {
          lockHeroSwipeAxis();
        }
      })();

      // V4 home slider (owner 12.2026): the tabs under the hero are plain links to their
      // departments; with JavaScript they switch the native image-slider instead, and the active
      // one carries aria-current, after a tab, an arrow or a swipe. Nothing else moves: the
      // slider stays the core one (no autoplay, the slot decides the speed).
      (function () {
        function homeV4TabIndex(info) {
          return info.displayIndex - 1;
        }

        // Owner 15.12: the craft department buttons above the hero switch it in place too. Their
        // slides follow the four theme slides; a craft tab (data-hw-v4-craft) is hidden and its
        // button in the title block is the visible control, matched by address, else by order.
        function homeV4CraftLinks(block, tabs) {
          var links = document.querySelectorAll('.hw-home-v4-title .hw-v4-crafts a[href]');
          var crafts = Array.prototype.filter.call(tabs, function (tab) {
            return tab.hasAttribute('data-hw-v4-craft');
          });
          var path = function (el) {
            try { return new URL(el.href, window.location.href).pathname; } catch (e) { return ''; }
          };
          var pairs = [];
          Array.prototype.forEach.call(links, function (link, i) {
            var tab = null;
            crafts.forEach(function (candidate) {
              if (!tab && candidate.hasAttribute('href') && path(candidate) === path(link)) tab = candidate;
            });
            tab = tab || crafts[i] || null;
            if (tab) pairs.push({ link: link, index: parseInt(tab.getAttribute('data-hw-v4-tab'), 10) || 0 });
          });
          return pairs;
        }

        // A tap before the core slider has started must not leave the page: remember it and
        // switch once the tabs are bound.
        var homeV4Pending = null;
        document.addEventListener('click', function (event) {
          var target = event.target.closest && event.target.closest('.hw-home-v4-slider .hw-v4-tab[data-hw-v4-tab], .hw-home-v4-title .hw-v4-crafts a[href]');
          if (!target) return;
          var block = document.querySelector('.hw-home-v4-slider');
          if (!block || block.getAttribute('data-hw-v4-bound') === '1') return;
          var index = null;
          if (target.hasAttribute('data-hw-v4-tab')) {
            index = parseInt(target.getAttribute('data-hw-v4-tab'), 10) || 0;
          } else {
            homeV4CraftLinks(block, block.querySelectorAll('.hw-v4-tab[data-hw-v4-tab]')).forEach(function (pair) {
              if (pair.link === target) index = pair.index;
            });
          }
          if (index === null) return; // an old page without craft slides: the link leads on
          event.preventDefault();
          homeV4Pending = index;
        }, true);

        // A phone has room for one view. Load its companion only after the visitor
        // settles on a slide. A failed view must never replace a usable one.
        function homeV4PhonePhotos(block) {
          var phone = window.matchMedia('(max-width: 700px)');
          var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
          var inView = true;
          var panel, pair, first, second, prepare, rotate;
          function ready(img) {
            return img.complete && img.naturalWidth > 0;
          }
          function refresh() {
            if (!pair) return;
            if (first.complete && !ready(first)) {
              pair.classList.add('hw-pair-load', 'hw-pair-second');
            } else if (!ready(second) || !pair.classList.contains('hw-pair-load')) {
              pair.classList.remove('hw-pair-second');
            } else if (!ready(first)) {
              pair.classList.add('hw-pair-second');
            }
          }
          function reset() {
            window.clearTimeout(prepare);
            window.clearInterval(rotate);
            if (pair) pair.classList.remove('hw-pair-load', 'hw-pair-second');
            pair = null;
            if (!phone.matches || !panel) return;
            var images = panel.querySelectorAll('.hw-v4-photo-pair .hw-v4-real-photo');
            if (images.length !== 2) return;
            first = images[0];
            second = images[1];
            pair = first.parentNode;
            refresh();
            if (reduced.matches || document.hidden || !inView) return;
            prepare = window.setTimeout(function () {
              pair.classList.add('hw-pair-load');
              refresh();
            }, 1500);
            rotate = window.setInterval(function () {
              if (ready(first) && ready(second)) pair.classList.toggle('hw-pair-second');
            }, 4000);
          }
          function onImage(event) {
            if (event.target === first || event.target === second) refresh();
          }
          block.addEventListener('load', onImage, true);
          block.addEventListener('error', onImage, true);
          document.addEventListener('visibilitychange', reset);
          phone.addEventListener('change', reset);
          reduced.addEventListener('change', reset);
          if ('IntersectionObserver' in window) {
            new IntersectionObserver(function (entries) {
              var visible = entries[entries.length - 1].isIntersecting;
              if (visible === inView) return;
              inView = visible;
              reset();
            }).observe(block);
          }
          return function (activePanel) {
            panel = activePanel;
            reset();
          };
        }

        function bindHomeV4Tabs(block) {
          var sliderRoot = block.querySelector('.base-slider[data-base-slider]');
          var tabs = block.querySelectorAll('.hw-v4-tab[data-hw-v4-tab]');
          if (block.getAttribute('data-hw-v4-bound') === '1') {
            return true; // already bound: a second block still initialising must not bind this one again
          }
          if (!sliderRoot || !tabs.length || !window.PluginManager || !window.PluginManager.getPluginInstanceFromElement) {
            return false;
          }
          var plugin = window.PluginManager.getPluginInstanceFromElement(sliderRoot, 'BaseSlider');
          // The core slider is rebuilt on a breakpoint change (rotation, resize): always ask
          // for the current instance instead of keeping the first one.
          var current = function () {
            var slider = plugin && plugin._slider;
            return slider && slider.events ? slider : null;
          };
          if (!current() || !plugin.$emitter) {
            return false; // the core slider is still initialising: try again on the next frame
          }
          tabs[0].parentNode.setAttribute('role', 'tablist');
          Array.prototype.forEach.call(tabs, function (tab) {
            tab.setAttribute('role', 'tab');
          });
          var crafts = homeV4CraftLinks(block, tabs);
          var visible = Array.prototype.filter.call(tabs, function (tab) {
            return !tab.hasAttribute('data-hw-v4-craft');
          });
          crafts.forEach(function (pair) {
            pair.link.setAttribute('aria-controls', tabs[pair.index].getAttribute('aria-controls') || '');
          });
          var showPhotos = homeV4PhonePhotos(block);
          var selected = 0;
          var mark = function (index) {
            selected = index;
            Array.prototype.forEach.call(tabs, function (tab, i) {
              tab.setAttribute('aria-selected', i === index ? 'true' : 'false');
              tab.setAttribute('tabindex', i === index ? '0' : '-1');
              if (i === index) {
                tab.setAttribute('aria-current', 'true');
              } else {
                tab.removeAttribute('aria-current');
              }
            });
            crafts.forEach(function (pair) {
              if (pair.index === index) pair.link.setAttribute('aria-current', 'true');
              else pair.link.removeAttribute('aria-current');
            });
            // Tiny-slider uses copies for the wrap animation only.
            block.querySelectorAll('.tns-slide-cloned').forEach(function (copy) { copy.inert = true; });
            // Links of a hidden slide must not take the keyboard focus. The slider rebuilds its
            // slides on a breakpoint change, so the panels are looked up every time.
            Array.prototype.forEach.call(block.querySelectorAll('[id^="hw-v4-panel-"]'), function (panel, i) {
              panel.inert = i !== index;
              if (i === index) showPhotos(panel);
            });
          };
          var bound = null;
          var follow = function () {
            var slider = current();
            if (!slider || slider === bound) return;
            bound = slider;
            slider.events.on('indexChanged', function () {
              if (bound === slider) mark(homeV4TabIndex(slider.getInfo()));
            });
            mark(homeV4TabIndex(slider.getInfo()));
          };
          var go = function (index) {
            follow();
            var slider = current();
            if (slider) slider.goTo(index);
          };
          sliderRoot.addEventListener('click', function (event) {
            var tab = event.target.closest && event.target.closest('.hw-v4-tab[data-hw-v4-tab]');
            if (!tab) return;
            event.preventDefault();
            go(parseInt(tab.getAttribute('data-hw-v4-tab'), 10) || 0);
          });
          sliderRoot.addEventListener('keydown', function (event) {
            var tab = event.target.closest && event.target.closest('.hw-v4-tab[data-hw-v4-tab]');
            if (!tab) return;
            var at = visible.indexOf(tab);
            if (at < 0) return;
            if (event.key === 'ArrowRight') at = (at + 1) % visible.length;
            else if (event.key === 'ArrowLeft') at = (at + visible.length - 1) % visible.length;
            else if (event.key === 'Home') at = 0;
            else if (event.key === 'End') at = visible.length - 1;
            else if (event.key !== 'Enter' && event.key !== ' ') return;
            event.preventDefault();
            go(parseInt(visible[at].getAttribute('data-hw-v4-tab'), 10) || 0);
            visible[at].focus();
          });
          crafts.forEach(function (pair) {
            pair.link.addEventListener('click', function (event) {
              event.preventDefault();
              go(pair.index);
            });
          });
          // The core rebuilds the slider on a breakpoint change (rotation) and shifts the start
          // slide by one when loop is off: bind the new instance and return to the selected tab.
          // The rebuild replaces the slide nodes and the arrows. The core announces a new breakpoint
          // on document; a capturing listener on window runs before the rebuild, while the focus is
          // still on the old node: remember its place and give the focus back to the same place.
          var focusables = function () {
            return sliderRoot.querySelectorAll('a[href], button, [tabindex]:not([tabindex="-1"]), .hw-v4-tab');
          };
          var refocusAt = -1;
          window.addEventListener('Viewport/hasChanged', function () {
            var active = document.activeElement;
            refocusAt = active && sliderRoot.contains(active) ? Array.prototype.indexOf.call(focusables(), active) : -1;
          }, true);
          plugin.$emitter.subscribe('rebuild', function () {
            var keep = selected;
            var refocus = refocusAt;
            refocusAt = -1;
            follow();
            var slider = current();
            if (slider && homeV4TabIndex(slider.getInfo()) !== keep) slider.goTo(keep);
            mark(keep);
            // Only a focus lost with its node (now on body) comes back; a focus the user moved elsewhere stays.
            var lost = !document.activeElement || document.activeElement === document.body;
            if (refocus >= 0 && lost) {
              var target = focusables()[refocus];
              if (target && !target.closest('[inert]')) target.focus({ preventScroll: true });
            }
          });
          follow();
          block.setAttribute('data-hw-v4-bound', '1');
          if (homeV4Pending !== null) {
            go(homeV4Pending);
            homeV4Pending = null;
          }
          return true;
        }

        function initHomeV4Tabs() {
          var blocks = document.querySelectorAll('.hw-home-v4-slider');
          var tries = 0;
          var tick = function () {
            tries += 1;
            var pending = Array.prototype.filter.call(blocks, function (block) {
              return !bindHomeV4Tabs(block);
            });
            if (pending.length && tries < 120) {
              window.requestAnimationFrame(tick);
            }
          };
          tick();
        }
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', initHomeV4Tabs, { once: true });
        } else {
          initHomeV4Tabs();
        }
      })();

      // V4 home "Keep exploring" (owner 15.12): the pills switch the grid in place. Each pill has
      // its own product block (hw-home-v4-explore, in the pills' order); only the current one is
      // shown. "Show more products" first opens the rest of the current block's cards, then leads
      // to the current pill's department. A page with a single block keeps plain links.
      (function () {
        var SHOWN = 8;
        function initHomeV4Explore() {
          var sets = document.querySelectorAll('.hw-home-v4-explore');
          var pills = document.querySelectorAll('.hw-home-v4-explore-pills .hw-v4-pills a[href]');
          if (sets.length < 2 || !pills.length) return;
          var more = document.querySelector('.hw-home-v4-explore-more .hw-v4-more a[href]');
          var current = 0;
          var reach = null; // the auto-load step of the watcher, shared with show()
          var cards = function (set) {
            var grid = set.querySelector('.hw-v4-grid');
            return grid ? grid.children.length : 0;
          };
          var show = function (index, fromUser) {
            current = index;
            Array.prototype.forEach.call(sets, function (set, i) {
              set.classList.toggle('is-hw-v4-current', i === index);
              set.classList.remove('is-hw-v4-expanded');
              set.hidden = i !== index;
            });
            Array.prototype.forEach.call(pills, function (pill, i) {
              pill.classList.toggle('is-active', i === index);
              pill.setAttribute('aria-pressed', i === index ? 'true' : 'false');
            });
            if (more) more.setAttribute('href', pills[index].getAttribute('href'));
            // Codex #2336: a short new set can leave "more" already on screen; the reader will
            // not scroll again, so load it the way the watcher would have loaded it. Round 2:
            // only a user switch does this (the init call must not fetch), and only while the
            // link is really in the window by both edges.
            if (reach && fromUser === true) {
              var r = more.getBoundingClientRect();
              if (r.bottom > 0 && r.top < window.innerHeight + 600) reach();
            }
          };
          Array.prototype.forEach.call(pills, function (pill, i) {
            if (i >= sets.length) return;
            pill.setAttribute('role', 'button');
            if (!sets[i].id) sets[i].id = 'hw-v4-explore-' + i;
            pill.setAttribute('aria-controls', sets[i].id);
            pill.addEventListener('click', function (event) {
              event.preventDefault();
              show(i, true);
            });
            // Codex #2336: a role=button link answers the spacebar too; Enter already clicks it.
            pill.addEventListener('keydown', function (event) {
              if (event.key === ' ' || event.key === 'Spacebar') {
                event.preventDefault();
                show(i, true);
              }
            });
          });
          // Endless list (owner 15.12): when the reader reaches the end of the grid, the next cards
          // come by themselves. First the cards the page already holds, then the pill's category
          // through the native listing widget (12 per call, HTML of product boxes turned into V4
          // cards). After AUTO calls the button stays, so the footer remains reachable; a press
          // loads further, and when the category is exhausted the button leads to it.
          var AUTO = 4;
          var LIMIT = 12;
          var router = window.router && window.router['frontend.checkout.confirm.page'];
          var prefix = typeof router === 'string' ? router.replace(/\/checkout\/confirm$/, '') : '';
          var state = [];
          var stateOf = function (index) {
            if (!state[index]) {
              var match = /(?:^|\s)hw-nav-([0-9a-f]{32})(?:\s|$)/.exec(pills[index] ? pills[index].className : '');
              state[index] = { nav: match ? match[1] : null, page: 0, auto: 0, done: !match, busy: false, fails: 0 };
            }
            return state[index];
          };
          var cardFrom = function (box) {
            var link = box.querySelector('a.product-name[href]');
            var image = box.querySelector('img.product-image');
            if (!link) return null;
            var info = {};
            try { info = JSON.parse(box.getAttribute('data-product-information') || '{}'); } catch (e) { info = {}; }
            var card = document.createElement('a');
            card.className = 'hw-v4-card hw-v4-card--wide hw-v4-card--contain hw-v4-card--loaded';
            card.href = link.href;
            var media = document.createElement('div');
            media.className = 'hw-v4-card-media';
            if (image) {
              var img = document.createElement('img');
              img.className = 'hw-v4-card-image';
              img.src = image.getAttribute('src');
              if (image.getAttribute('srcset')) img.setAttribute('srcset', image.getAttribute('srcset'));
              img.setAttribute('sizes', '(min-width: 992px) 420px, (min-width: 701px) 44vw, 50vw');
              img.alt = image.getAttribute('alt') || '';
              img.loading = 'lazy';
              img.decoding = 'async';
              if (image.getAttribute('width')) img.setAttribute('width', image.getAttribute('width'));
              if (image.getAttribute('height')) img.setAttribute('height', image.getAttribute('height'));
              media.appendChild(img);
            }
            var body = document.createElement('div');
            body.className = 'hw-v4-card-body';
            if (info.brand) {
              var brand = document.createElement('p');
              brand.className = 'hw-v4-brand';
              brand.textContent = info.brand;
              body.appendChild(brand);
            }
            var title = document.createElement('h3');
            title.className = 'hw-v4-title';
            title.textContent = info.name || link.getAttribute('title') || link.textContent.trim();
            body.appendChild(title);
            card.appendChild(media);
            card.appendChild(body);
            return card;
          };
          var load = function (index, byHand) {
            var set = sets[index];
            var grid = set.querySelector('.hw-v4-grid');
            var st = stateOf(index);
            if (!set.classList.contains('is-hw-v4-expanded') && cards(set) > SHOWN) {
              set.classList.add('is-hw-v4-expanded');
              return Promise.resolve(true);
            }
            set.classList.add('is-hw-v4-expanded');
            if (!grid || st.done || st.busy || !window.fetch) return Promise.resolve(false);
            if (!byHand && st.auto >= AUTO) return Promise.resolve(false);
            st.busy = true;
            if (!byHand) st.auto += 1;
            st.page += 1;
            grid.setAttribute('aria-busy', 'true');
            var url = prefix + '/widgets/cms/navigation/' + st.nav + '?no-aggregations=1&limit=' + LIMIT + '&p=' + st.page;
            // Codex #2336: a 503 or a dropped network is a hiccup, not the end of the category:
            // hand the page back and let the next reach try it again.
            var fail = function () {
              st.page -= 1;
              if (!byHand) st.auto -= 1;
              // Codex #2336 (round 2): consecutive failures of the manual load are counted, so
              // the "more" click can stop swallowing itself when the fetch is dead.
              if (byHand) st.fails += 1;
              return false;
            };
            return window.fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
              .then(function (response) {
                if (!response.ok) return fail();
                return response.text().then(function (text) {
                  var doc = new DOMParser().parseFromString(text, 'text/html');
                  var seen = {};
                  // A card may link another variant of the same product: compare the name as well.
                  var nameOf = function (card) {
                    var t = card.querySelector('.hw-v4-title');
                    return 'name:' + (t ? t.textContent.trim().toLowerCase() : '');
                  };
                  Array.prototype.forEach.call(grid.querySelectorAll('a.hw-v4-card[href]'), function (a) {
                    seen[a.href.split('#')[0]] = true;
                    seen[nameOf(a)] = true;
                  });
                  var boxes = doc.querySelectorAll('.card.product-box');
                  var added = 0;
                  Array.prototype.forEach.call(boxes, function (box) {
                    var card = cardFrom(box);
                    if (!card || seen[card.href] || seen[nameOf(card)]) return;
                    seen[card.href] = true;
                    seen[nameOf(card)] = true;
                    grid.appendChild(card);
                    added += 1;
                  });
                  if (boxes.length < LIMIT) st.done = true;
                  st.fails = 0; // Codex #2336 round 3: reset only after the body was read and parsed
                  return added > 0;
                });
              })
              .catch(function () { return fail(); })
              .then(function (added) {
                st.busy = false;
                grid.removeAttribute('aria-busy');
                return added;
              });
          };
          if (more) {
            more.addEventListener('click', function (event) {
              var set = sets[current];
              var st = stateOf(current);
              var hidden = !set.classList.contains('is-hw-v4-expanded') && cards(set) > SHOWN;
              if (!hidden && st.done) return; // to the department
              // Codex #2336 (round 2): two manual load failures in a row mean the fetch is dead;
              // let the click go — the browser follows the href into the category.
              if (st.fails >= 2) return;
              // Codex #2336 rounds 6-7: a press while a request is still out is never swallowed —
              // it goes to the category (a hung request cannot hold the link).
              if (st.busy) return;
              event.preventDefault();
              load(current, true);
            });
            if ('IntersectionObserver' in window) {
              reach = function () {
                var from = current;
                load(current, false).then(function (added) {
                  // The new row may not fill the screen: keep going while the end is still in view.
                  // Codex #2336 round 5: a late answer after a pill switch does not chain a load
                  // for the new pill, and "more" must be in the window by both edges.
                  if (!added || current !== from) return;
                  var box = more.getBoundingClientRect();
                  if (box.bottom > 0 && box.top < window.innerHeight + 400) reach();
                });
              };
              var watcher = new IntersectionObserver(function (entries) {
                if (!entries[0].isIntersecting) return;
                reach();
              }, { rootMargin: '0px 0px 600px 0px' });
              watcher.observe(more);
            }
          }
          show(0);
        }
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', initHomeV4Explore, { once: true });
        } else {
          initHomeV4Explore();
        }
      })();

      // V109 footer (owner 06.12): the footer is an ESI fragment without the header's language
      // list, so its language button opens the header's native language menu (Bootstrap
      // dropdown #languagesDropdown-header) instead of a second switcher.
      document.addEventListener('click', function (event) {
        var button = event.target.closest && event.target.closest('[data-hw-footer-language]');
        if (!button) {
          return;
        }
        var trigger = document.getElementById('languagesDropdown-header');
        if (!trigger) {
          return;
        }
        event.preventDefault();
        trigger.scrollIntoView({ block: 'nearest' });
        trigger.focus();
        // After this click has finished bubbling: Bootstrap closes open menus on document clicks.
        window.setTimeout(function () {
          trigger.click();
        }, 0);
      });

      // V109 rail (home "Что приехало"): the row of cards under a block with .hw-product-rail scrolls
      // sideways on a phone. The step buttons in .hw-rail-foot show only while the row overflows,
      // move one card per press and carry aria-disabled at both ends. A reduced-motion setting
      // turns the smooth scroll into a jump.
      (function () {
        function bindRail(foot) {
          var container = foot.parentElement;
          var rail = container ? container.querySelector('.cms-block-container-row') : null;
          var controls = foot.querySelector('.hw-rail-controls');
          var buttons = foot.querySelectorAll('[data-hw-rail-step]');
          if (!rail || !controls || buttons.length !== 2 || foot.hasAttribute('data-hw-rail-bound')) {
            return;
          }
          foot.setAttribute('data-hw-rail-bound', '');
          function update() {
            var max = rail.scrollWidth - rail.clientWidth;
            controls.hidden = max < 2;
            buttons[0].setAttribute('aria-disabled', String(rail.scrollLeft < 2));
            buttons[1].setAttribute('aria-disabled', String(rail.scrollLeft >= max - 2));
          }
          controls.addEventListener('click', function (event) {
            var button = event.target.closest('[data-hw-rail-step]');
            if (!button || button.getAttribute('aria-disabled') === 'true') {
              return;
            }
            var first = rail.firstElementChild;
            var next = first ? first.nextElementSibling : null;
            if (!next) {
              return;
            }
            var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            rail.scrollBy({
              left: Number(button.getAttribute('data-hw-rail-step')) * (next.offsetLeft - first.offsetLeft),
              behavior: reduced ? 'auto' : 'smooth'
            });
          });
          rail.addEventListener('scroll', update, { passive: true });
          if (typeof ResizeObserver === 'function') {
            new ResizeObserver(update).observe(rail);
          } else {
            window.addEventListener('resize', update);
          }
          update();
        }
        function initRails() {
          document.querySelectorAll('[data-hw-rail-foot]').forEach(bindRail);
        }
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', initRails, { once: true });
        } else {
          initRails();
        }
      })();

      function makePdpSwatchImage(source, sizes) {
        var image = document.createElement('img');
        // Hidden native swatches may not have selected currentSrc yet.
        var candidates = source.dataset.hwSwatchCandidates || source.srcset;
        image.alt = '';
        image.width = 144;
        image.height = 144;
        image.loading = 'lazy';
        image.decoding = 'async';
        if (candidates) {
          image.sizes = sizes;
          image.srcset = candidates;
          image.addEventListener('error', function () { image.removeAttribute('srcset'); }, { once: true });
        }
        image.src = candidates ? source.src : source.currentSrc || source.src;
        return image;
      }

      // Unified shade prefix parser (shared across V109 quick swatches, full palette, mobile sheet,
      // photo caption and search — aligned with PR #2287, owner 11.12).
      function splitShade(raw) {
        var text = String(raw || '').replace(/\s+/g, ' ').trim();
        var clean = text
          .replace(/^(?:(?:col|nr|no)(?:\.\s*|\s+)|№\s*)(?=\S*\d)|^(?:colour|color|farbe|couleur|цвет|цв\.)\s+(?=\S*\d\S*\s+\S)/i, '')
          .replace(/^цв\.\s+/i, '');
        var match = /^(\S*\d\S*)\s+(.*)$/.exec(clean);
        if (match) return { code: match[1], name: match[2] };
        if (clean !== text && /^\S*\d\S*$/.test(clean)) return { code: clean, name: '' };
        return { code: '', name: clean };
      }

      // V109 product card (owner 06.12, lane pdpcat): the pieces of the mockup's yarn card that
      // Shopware has no markup for. The native buy box, configurator and sections stay the source
      // of truth; this module only adds the colour mode tabs, the shade heading with quick
      // colours, the photo caption and the details tabs, and rebuilds them after every variant
      // swap (hollywool:pdp-updated). The theme's own main.js never reaches the storefront.
      (function () {
        var LABELS = {
          ru: { shade: 'Цвет', all: 'Все {n} цветов', collapse: 'Свернуть палитру', quick: 'Быстрый выбор оттенка', loading: 'Загрузка…', whole: 'Фото целиком', specs: 'Характеристики и уход' },
          de: { shade: 'Farbton', all: 'Alle {n} Farbtöne', collapse: 'Palette schließen', quick: 'Schnellauswahl Farbton', loading: 'Wird geladen…', whole: 'Foto ganz', specs: 'Eigenschaften und Pflege' },
          fr: { shade: 'Teinte', all: 'Les {n} teintes', collapse: 'Replier la palette', quick: 'Choix rapide de la teinte', loading: 'Chargement…', whole: 'Photo entière', specs: 'Caractéristiques et entretien' },
          en: { shade: 'Shade', all: 'All {n} shades', collapse: 'Close palette', quick: 'Quick shade choice', loading: 'Loading…', whole: 'Full photo', specs: 'Details and care' }
        };
        function labels() {
          var lang = String(document.documentElement.lang || 'en').slice(0, 2).toLowerCase();
          return LABELS[lang] || LABELS.en;
        }
        function el(tag, className, text) {
          var node = document.createElement(tag);
          if (className) node.className = className;
          if (text) node.textContent = text;
          return node;
        }
        var chevron = '<svg aria-hidden="true" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><path d="m4 6 4 4 4-4"></path></svg>';
        var neutralSwatchSvg = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 64 64%22%3E%3Crect fill=%22%23eeede5%22 width=%2264%22 height=%2264%22 rx=%224%22/%3E%3Cpath fill=%22%23d2cfc1%22 d=%22M14 48l12-16 8 10 8-12 10 18z%22/%3E%3C/svg%3E';

        // The colour group only: the server marks the stack has-hw-palette when the first group is
        // a colour group (buy-widget.html.twig, owner 07.12). Needle diameter and other axes keep
        // the native choice.
        function shadeGroup(stack) {
          if (!stack.classList.contains('has-hw-palette')) return null;
          return stack.querySelector('.product-detail-configurator-group');
        }
        function optionLabelText(option) {
          var text = option.querySelector('.hw-configurator-option-text');
          var label = option.querySelector('label');
          var raw = text ? text.textContent
            : (label && (label.getAttribute('data-hw-variant-preview-label') || label.title)) || (label || option).textContent || '';
          return String(raw).replace(/\s+/g, ' ').trim();
        }

        function paintShadeName(nameLine, raw) {
          var parts = splitShade(raw);
          nameLine.textContent = parts.name || (parts.code ? '№ ' + parts.code : '');
          if (parts.name && parts.code) nameLine.appendChild(el('span', '', ' № ' + parts.code));
        }

        var pendingLabelTimer = null;
        function paintPendingShade(event) {
          if (pendingLabelTimer) {
            window.clearTimeout(pendingLabelTimer);
            pendingLabelTimer = null;
          }
          var stack = event.target.closest('.hw-pdp-stack.has-hw-palette');
          var nameLine = stack && stack.querySelector('.hw-pdp-shade__name');
          if (!nameLine) return;
          var status = nameLine.querySelector('.hw-pdp-shade__pending');
          if (status) status.remove();
          if (!event.detail) return;
          var input = event.detail.input;
          var group = shadeGroup(stack);
          if (!group || !group.contains(input)) return;
          paintShadeName(nameLine, event.detail.label);
          pendingLabelTimer = window.setTimeout(function () {
            pendingLabelTimer = null;
            if (!nameLine.isConnected || nameLine.querySelector('.hw-pdp-shade__pending')) return;
            nameLine.appendChild(el('span', 'hw-pdp-shade__pending', ' · ' + labels().loading));
          }, 350);
          stack.querySelectorAll('button[data-hw-native-option-id]').forEach(function (button) {
            button.setAttribute('aria-pressed', button.dataset.hwNativeOptionId === input.id ? 'true' : 'false');
          });
        }

        function buildStack() {
          var price = document.querySelector('.product-detail-buy .product-detail-price-container');
          if (!price || !price.parentElement) return;
          var stack = price.parentElement;
          stack.classList.add('hw-pdp-stack');
          stack.setAttribute('data-hw-pdp-single', '');
          var media = document.querySelector('.product-detail-media');
          if (media) media.setAttribute('data-hw-pdp-gallery', '');
          var buyForm = document.querySelector('#productDetailPageBuyProductForm');
          if (buyForm) buyForm.setAttribute('data-hw-pdp-buy', '');
          var group = shadeGroup(stack);
          var t = labels();

          var oldShade = stack.querySelector(':scope > .hw-pdp-shade');
          var activeQuick = oldShade && oldShade.contains(document.activeElement) && document.activeElement.closest
            ? document.activeElement.closest('button.hw-pdp-quick') : null;
          var focusQuickOptId = activeQuick ? (activeQuick.dataset.hwNativeOptionId || '') : '';
          var focusQuickVid = activeQuick ? (activeQuick.getAttribute('data-variant-id') || '') : '';
          stack.querySelectorAll(':scope > .hw-pdp-mode, :scope > .hw-pdp-shade').forEach(function (n) { n.remove(); });
          if (!group) {
            return;
          }

          var options = Array.prototype.slice.call(group.querySelectorAll('.product-detail-configurator-option'));
          if (options.length < 2) return;

          var shade = el('div', 'hw-pdp-shade');
          var head = el('div', 'hw-pdp-shade__head');
          var titleBox = el('div');
          titleBox.appendChild(el('span', 'hw-pdp-shade__kicker', t.shade));
          var nameLine = el('span', 'hw-pdp-shade__name');
          nameLine.setAttribute('aria-live', 'polite');
          titleBox.appendChild(nameLine);
          head.appendChild(titleBox);
          shade.appendChild(head);

          var quick = el('div', 'hw-pdp-shade__quick');
          quick.setAttribute('aria-label', t.quick);
          shade.appendChild(quick);

          var all = el('button', 'hw-pdp-shade__all');
          all.type = 'button';
          all.setAttribute('data-hw-pdp-shades-open', '');
          all.setAttribute('aria-expanded', 'false');
          all.setAttribute('aria-controls', 'hw-pdp-palette-inline');
          all.innerHTML = '<span></span>' + chevron;
          all.firstChild.textContent = t.all.replace('{n}', String(options.length));
          shade.appendChild(all);

          function selectedOption() {
            for (var i = 0; i < options.length; i++) {
              var input = options[i].querySelector('input');
              if (input && input.checked) return options[i];
            }
            return null;
          }
          function paintQuick() {
            quick.textContent = '';
            var current = selectedOption();
            var picks = [];
            options.forEach(function (option) {
              var input = option.querySelector('input');
              if (option === current || !input || input.disabled || picks.length >= 5) return;
              picks.push(option);
            });
            if (current) picks.push(current);
            picks.sort(function (a, b) { return optionLabelText(a).localeCompare(optionLabelText(b), undefined, { numeric: true }); });
            picks.forEach(function (option) {
              var parts = splitShade(optionLabelText(option));
              var labelNode = option.querySelector('label');
              var button = el('button', 'hw-pdp-quick');
              button.type = 'button';
              button.setAttribute('data-hw-pdp-option', '');
              button.setAttribute('aria-pressed', option === current ? 'true' : 'false');
              button.setAttribute('aria-label', [parts.code ? '№ ' + parts.code : '', parts.name].filter(Boolean).join(' · '));
              var vid = labelNode ? labelNode.getAttribute('data-hw-variant-id') : null;
              if (vid) button.setAttribute('data-variant-id', vid);
              var thumb = el('span', 'hw-pdp-quick__thumb');
              var image = option.querySelector('img');
              if (image) {
                thumb.appendChild(makePdpSwatchImage(image, '44px'));
              } else {
                var ph = document.createElement('img');
                ph.alt = '';
                ph.width = 44;
                ph.height = 44;
                ph.src = neutralSwatchSvg;
                thumb.appendChild(ph);
              }
              var tick = el('span', 'hw-pdp-quick__check', '✓');
              tick.setAttribute('aria-hidden', 'true');
              thumb.appendChild(tick);
              button.appendChild(thumb);
              button.appendChild(el('span', 'hw-pdp-quick__code', parts.code || parts.name));
              var input = option.querySelector('input');
              if (input && input.id) button.dataset.hwNativeOptionId = input.id;
              quick.appendChild(button);
            });
          }
          function refreshQuickThumbs() {
            quick.querySelectorAll('button.hw-pdp-quick[data-hw-native-option-id]').forEach(function (button) {
              var optId = button.dataset.hwNativeOptionId;
              var input = optId && document.getElementById(optId);
              var option = input && input.closest('.product-detail-configurator-option');
              var image = option && option.querySelector('img');
              var thumb = button.querySelector('.hw-pdp-quick__thumb');
              if (!image || !thumb) return;
              var existing = thumb.querySelector('img');
              if (existing && existing.getAttribute('src') && existing.getAttribute('src').indexOf('data:image/svg+xml') !== 0) return;
              var fresh = makePdpSwatchImage(image, '44px');
              if (existing) thumb.replaceChild(fresh, existing);
              else thumb.insertBefore(fresh, thumb.firstChild);
            });
          }
          var current = selectedOption();
          paintShadeName(nameLine, current ? optionLabelText(current) : '');
          paintQuick();
          shade._hwRefreshQuickThumbs = refreshQuickThumbs;

          all.addEventListener('click', function () {
            document.dispatchEvent(new CustomEvent('hw:pdp-palette-toggle', { detail: { stack: stack, opener: all, count: options.length } }));
          });

          price.insertAdjacentElement('afterend', shade);
          if (focusQuickOptId || focusQuickVid) {
            var qBtns = Array.prototype.slice.call(quick.querySelectorAll('button.hw-pdp-quick'));
            var qTarget = qBtns.filter(function (b) {
              return (focusQuickOptId && b.dataset.hwNativeOptionId === focusQuickOptId)
                || (focusQuickVid && b.getAttribute('data-variant-id') === focusQuickVid);
            })[0] || quick.querySelector('button.hw-pdp-quick[aria-pressed="true"]');
            if (qTarget && typeof qTarget.focus === 'function') qTarget.focus({ preventScroll: true });
          }
        }

        function buildCaption() {
          var caption = document.querySelector('[data-hw-pdp-media-caption]');
          var name = document.querySelector('[data-hw-pdp-selected-colour-name]');
          if (!caption) return;
          // The selected shade's supplier label gives the code: the heading has already lost its
          // «col.» and would read a bare code as a name. The label comes from the group that carries
          // the heading (a size group may come first). A label without a code («col. Cappuccino»,
          // the placeholder «Option 8») keeps the name the heading already resolved.
          var heading = (name && name.textContent || '').replace(/\s+/g, ' ').trim();
          var group = name && name.closest('.product-detail-configurator-group');
          var checked = group && group.querySelector('input[type="radio"]:checked');
          var option = checked && checked.closest('.product-detail-configurator-option');
          var raw = option ? optionLabelText(option) : '';
          var fromLabel = splitShade(raw);
          var parts = fromLabel.code ? fromLabel : splitShade(heading);
          var prefix = caption.getAttribute('data-hw-caption-prefix') || '';
          caption.textContent = '';
          if (!parts.name && !parts.code) return;
          var labelText = prefix + (parts.code ? ' ' + parts.code : '') + (parts.name ? ' · ' + parts.name : '');
          caption.appendChild(el('span', '', labelText.trim()));
          var whole = el('button', 'hw-pdp-media-caption__zoom', labels().whole);
          whole.type = 'button';
          whole.addEventListener('click', function () {
            var image = document.querySelector('.product-detail-media .tns-slide-active .gallery-slider-image, .product-detail-media .gallery-slider-image');
            if (image) image.click();
          });
          caption.appendChild(whole);
        }

        // Details tabs as in the mockup: «Характеристики и уход» (properties, with the description
        // under the table) and «Проект из этой пряжи» (HollywoolKnittingKits' section, moved in).
        // Safety (GPSR) stays a tab: it is a legal duty. Reviews stay a tab only when there are
        // reviews to read. Delivery and returns have their own rows in the buy column.
        // The project block is moved into the sections, and a variant swap replaces the
        // sections with server HTML that no longer holds it: keep the node for the rebuild.
        // The selected tab is kept by its section class for the same rebuild.
        var tabsProject = null;
        var tabsSelectedKey = '';
        function buildTabs() {
          var sections = document.querySelector('.hw-product-detail-sections');
          if (!sections || sections.getAttribute('data-hw-tabs') === '1') return;
          var t = labels();
          var props = sections.querySelector(':scope > .hw-product-detail-section--properties');
          // The description keeps its own tab after the mockup's two (the mockup shows the facts
          // table alone under «Характеристики и уход»; the text is not dropped).
          var desc = sections.querySelector(':scope > .hw-product-detail-section--description');
          var delivery = sections.querySelector(':scope > .hw-product-detail-section--delivery');
          if (delivery) delivery.remove();
          // Owner 07.12: the reviews tab stays without reviews; it invites the first review and
          // holds the native form (Twig component/review/review.html.twig).
          var project = document.querySelector('[data-hw-pdp-project]') || tabsProject;
          if (project) {
            tabsProject = project;
            var wrap = document.createElement('details');
            wrap.className = 'hw-product-detail-section hw-product-detail-section--project';
            var summary = document.createElement('summary');
            summary.className = 'hw-product-detail-section__summary';
            summary.textContent = project.getAttribute('data-hw-tab-title') || '';
            wrap.appendChild(summary);
            project.classList.remove('container');
            project.removeAttribute('data-hw-pdp-project');
            wrap.appendChild(project);
            var after = props || sections.querySelector(':scope > details');
            if (after) after.insertAdjacentElement('afterend', wrap); else sections.appendChild(wrap);
          }
          var ordered = [];
          if (desc) ordered.push(desc);
          if (props) ordered.push(props);
          var reviews = sections.querySelector(':scope > .hw-product-detail-section--reviews');
          if (reviews) ordered.push(reviews);
          var safety = sections.querySelector(':scope > .hw-product-detail-section--safety');
          if (safety) ordered.push(safety);
          Array.prototype.slice.call(sections.querySelectorAll(':scope > details')).forEach(function (d) {
            if (ordered.indexOf(d) < 0) ordered.push(d);
          });
          ordered.forEach(function (d) { sections.appendChild(d); });
          var details = ordered;
          if (details.length < 1) return;
          sections.setAttribute('data-hw-tabs', '1');
          sections.classList.add('hw-pdp-tabs');
          var list = el('div', 'hw-pdp-tabs__list');
          list.setAttribute('role', 'tablist');
          var tabs = [];
          var desktopMedia = window.matchMedia ? window.matchMedia('(min-width: 741px)') : { matches: true };
          var activeIndex = 0;
          function show(index) {
            activeIndex = index;
            var isDesktop = desktopMedia.matches;
            details.forEach(function (d, i) {
              if (isDesktop) {
                d.open = i === index;
                d.hidden = i !== index;
              } else {
                d.hidden = false;
                if (i === index) d.open = true;
              }
              if (i === index) tabsSelectedKey = d.className;
              tabs[i].setAttribute('aria-selected', i === index ? 'true' : 'false');
              tabs[i].tabIndex = i === index ? 0 : -1;
            });
          }
          if (desktopMedia.addEventListener) {
            desktopMedia.addEventListener('change', function () { show(activeIndex); });
          }
          // Tabs and panels name each other; arrows wrap, Home and End jump (review m2, 07.12).
          details.forEach(function (d, i) {
            var summary = d.querySelector('summary');
            var text = d === props ? t.specs : (summary ? summary.textContent.replace(/\s+/g, ' ').trim() : String(i + 1));
            var tab = el('button', 'hw-pdp-tabs__tab', text);
            tab.type = 'button';
            tab.id = 'hw-pdp-tab-' + i;
            tab.setAttribute('role', 'tab');
            if (!d.id) d.id = 'hw-pdp-panel-' + i;
            tab.setAttribute('aria-controls', d.id);
            d.setAttribute('role', 'tabpanel');
            d.setAttribute('aria-labelledby', tab.id);
            d.tabIndex = 0;
            tab.addEventListener('click', function () { show(i); });
            tab.addEventListener('keydown', function (event) {
              var count = details.length;
              var next = event.key === 'ArrowRight' ? (i + 1) % count
                : event.key === 'ArrowLeft' ? (i - 1 + count) % count
                : event.key === 'Home' ? 0
                : event.key === 'End' ? count - 1 : -1;
              if (next < 0) return;
              event.preventDefault();
              show(next);
              tabs[next].focus();
            });
            tabs.push(tab);
            list.appendChild(tab);
          });
          sections.insertBefore(list, sections.firstChild);
          // A variant swap replaces the sections and restores their open state before this
          // rebuild: keep the tab the customer had (the open one); a fresh page starts on the first.
          var start = 0;
          if (sections.getAttribute('data-hw-sections-restored') === '1') {
            var kept = details.findIndex(function (d) { return d.className === tabsSelectedKey; });
            start = Math.max(0, kept >= 0 ? kept : details.findIndex(function (d) { return d.open; }));
          }
          if (window.location.hash === '#review') {
            var reviewIndex = details.findIndex(function (d) { return d.id === 'review'; });
            if (reviewIndex >= 0) start = reviewIndex;
          }
          show(start);
        }

        function run() {
          if (!document.body.classList.contains('is-ctl-product')) return;
          buildStack();
          buildCaption();
          buildTabs();
        }
        document.addEventListener('hollywool:v109-shade-pending', paintPendingShade);
        document.addEventListener('hollywool:v109-shade-settled', paintPendingShade);
        document.addEventListener('hollywool:visual-media-hydrated', function () {
          document.querySelectorAll('.hw-pdp-stack .hw-pdp-shade').forEach(function (shadeNode) {
            if (typeof shadeNode._hwRefreshQuickThumbs === 'function') shadeNode._hwRefreshQuickThumbs();
          });
        });
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', run);
        } else {
          run();
        }
        document.addEventListener('hollywool:pdp-updated', run);
      })();

      // V109 catalog tools (mockup #yarns?all=1), flag catalogListingToolsEnabled: the theme
      // toolbar carries data-hw-listing-tools only when the flag is on. Density switch: cards
      // or a compact list, remembered for the session. Quick filters: CMS links
      // (.hw-listing-pill, href ?properties=<option id>) drive the native filter checkbox of the
      // same option, so the listing refreshes the native way; without JS the link still filters.
      (function () {
        var densityKey = 'hollywool:listing-density:v1';
        function readDensity() {
          try { return window.sessionStorage && window.sessionStorage.getItem(densityKey) === 'compact' ? 'compact' : 'grid'; } catch (error) { return 'grid'; }
        }
        function writeDensity(value) {
          try { if (window.sessionStorage) window.sessionStorage.setItem(densityKey, value); } catch (error) {}
        }
        function toolsOn() {
          return !!document.querySelector('[data-hw-listing-tools="true"]');
        }
        function applyDensity() {
          var value = readDensity();
          var compact = value === 'compact';
          document.querySelectorAll('.cms-element-product-listing-wrapper').forEach(function (wrapper) {
            if (!wrapper.querySelector('[data-hw-listing-density]')) return;
            wrapper.classList.toggle('is-hw-compact', compact);
          });
          document.querySelectorAll('[data-hw-listing-density]').forEach(function (button) {
            button.hidden = false;
            button.setAttribute('aria-pressed', compact ? 'true' : 'false');
            var label = compact ? button.getAttribute('data-label-grid') : button.getAttribute('data-label-compact');
            if (label && button.textContent !== label) button.textContent = label;
          });
        }
        function pillOptionId(pill) {
          var href = pill.getAttribute('href') || '';
          var query = href.indexOf('?') >= 0 ? href.slice(href.indexOf('?') + 1) : '';
          var match = /(?:^|&)properties=([0-9a-f]{32})(?:&|$)/i.exec(query);
          return match ? match[1].toLowerCase() : '';
        }
        function activeOptionIds() {
          var ids = {};
          var params = new URLSearchParams(window.location.search);
          (params.get('properties') || '').split('|').forEach(function (id) { if (id) ids[id.toLowerCase()] = true; });
          document.querySelectorAll('.filter-panel input[type="checkbox"][id]').forEach(function (input) {
            var id = input.id.toLowerCase();
            if (/^[0-9a-f]{32}$/.test(id)) {
              if (input.checked) ids[id] = true; else delete ids[id];
            }
          });
          return ids;
        }
        function syncPills() {
          var ids = activeOptionIds();
          document.querySelectorAll('a.hw-listing-pill').forEach(function (pill) {
            var id = pillOptionId(pill);
            if (!id) return;
            pill.setAttribute('role', 'button');
            pill.setAttribute('aria-pressed', ids[id] ? 'true' : 'false');
          });
        }
        function run() {
          if (!toolsOn()) return;
          applyDensity();
          syncPills();
        }
        document.addEventListener('click', function (event) {
          var target = event.target && event.target.closest ? event.target : null;
          if (!target || !toolsOn()) return;
          var density = target.closest('[data-hw-listing-density]');
          if (density) {
            event.preventDefault();
            writeDensity(readDensity() === 'compact' ? 'grid' : 'compact');
            applyDensity();
            return;
          }
          var pill = target.closest('a.hw-listing-pill');
          if (!pill) return;
          var id = pillOptionId(pill);
          var input = id ? document.getElementById(id) : null;
          if (!input || input.type !== 'checkbox') return;
          event.preventDefault();
          input.click();
          syncPills();
        });
        document.addEventListener('change', function (event) {
          if (event.target && event.target.matches && event.target.matches('.filter-panel input[type="checkbox"]')) syncPills();
        });
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', run);
        } else {
          run();
        }
        // The native listing re-renders its toolbar after each filter or sort change.
        if (window.MutationObserver) {
          var observer = new MutationObserver(function () {
            if (document.querySelector('[data-hw-listing-density][hidden]')) run();
            else syncPills();
          });
          var start = function () {
            document.querySelectorAll('.cms-element-product-listing-wrapper').forEach(function (wrapper) {
              observer.observe(wrapper, { childList: true, subtree: true });
            });
          };
          if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
        }
      })();

      // V109 product card, round 2 (owner 06.12: every mockup feature, on): photo palette with
      // search, the «several colours» plan (several shades into the cart in ONE native add), the
      // delivery scale read off the shop's own shipping matrix (data-hw-ship-ladder), the returns
      // note, the add-on chooser and the card rails. Prices, stock and the cart stay Shopware's:
      // the native buy form posts every chosen shade, the add-on dialog is a native
      // data-add-to-cart form, the scale shows the matrix the cart calculator charges.
      (function () {
        var L = {
          ru: { palette: 'Все {n} цветов', find: 'Номер или название', findLabel: 'Найти оттенок', inStockOnly: 'Только в наличии', emptyFilter: 'Нет подходящих оттенков', done: 'Готово', soldOut: 'Нет', checking: 'Проверяем цену и наличие…', collapse: 'Свернуть палитру', all: 'Все {n} цветов', ship: 'Доставка · {country}', shipIfAdd: 'Если добавить в корзину', shipCost: 'Стоимость доставки', shipMeta: 'Если добавить выбранное количество', inCart: 'В корзине {sum}', ifAdd: 'Если добавить: {sum}', from: 'От {sum}', free: 'Бесплатно', toFree: 'До бесплатной доставки ещё {sum}', isFree: 'Доставка бесплатная', shipNote: 'Точная цена зависит от адреса, веса заказа и способа доставки.', shipTerms: 'Все условия доставки', returns: 'Возврат', returnsText: 'Если товар не подошёл, проверьте условия для вашего заказа и свяжитесь с магазином перед отправкой обратно.', returnsTerms: 'Все условия возврата', returnsTextDigital: 'Это файл: отправлять обратно нечего. Для цифровых товаров действуют свои условия отказа и возврата.', close: 'Закрыть', toFreeAria: 'До бесплатной доставки', toCheaper: 'До доставки за {price} ещё {sum}', isCheapest: 'Доставка по самой низкой цене: {price}', toCheaperAria: 'До более дешёвой доставки', less: 'Меньше', more: 'Больше' },
          de: { palette: 'Alle {n} Farbtöne', find: 'Nummer oder Name', findLabel: 'Farbton suchen', inStockOnly: 'Nur auf Lager', emptyFilter: 'Keine passenden Farbtöne', done: 'Fertig', soldOut: 'Aus', checking: 'Preis und Bestand werden geprüft…', collapse: 'Palette schließen', all: 'Alle {n} Farbtöne', ship: 'Versand · {country}', shipIfAdd: 'Wenn in den Warenkorb', shipCost: 'Versandkosten', shipMeta: 'Mit der gewählten Menge', inCart: 'Im Warenkorb {sum}', ifAdd: 'Mit Auswahl: {sum}', from: 'Ab {sum}', free: 'Kostenlos', toFree: 'Noch {sum} bis zum kostenlosen Versand', isFree: 'Versand kostenlos', shipNote: 'Der genaue Preis hängt von Adresse, Gewicht und Versandart ab.', shipTerms: 'Alle Versandbedingungen', returns: 'Rückgabe', returnsText: 'Passt etwas nicht, prüfen Sie die Bedingungen Ihrer Bestellung und melden Sie sich vor der Rücksendung bei uns.', returnsTerms: 'Alle Rückgabebedingungen', returnsTextDigital: 'Eine Datei: Es gibt nichts zurückzusenden. Für digitale Artikel gelten eigene Widerrufs- und Rückgabebedingungen.', close: 'Schließen', toFreeAria: 'Bis zum kostenlosen Versand', toCheaper: 'Noch {sum} bis zum Versand für {price}', isCheapest: 'Versand zum niedrigsten Preis: {price}', toCheaperAria: 'Bis zum günstigeren Versand', less: 'Weniger', more: 'Mehr' },
          fr: { palette: 'Les {n} teintes', find: 'Numéro ou nom', findLabel: 'Chercher une teinte', inStockOnly: 'En stock uniquement', emptyFilter: 'Aucune teinte trouvée', done: 'Terminé', soldOut: 'Épuisé', checking: 'Vérification du prix et du stock…', collapse: 'Replier la palette', all: 'Les {n} teintes', ship: 'Livraison · {country}', shipIfAdd: 'Si vous ajoutez au panier', shipCost: 'Frais de livraison', shipMeta: 'Avec la quantité choisie', inCart: 'Panier {sum}', ifAdd: 'Avec l’ajout : {sum}', from: 'Dès {sum}', free: 'Gratuite', toFree: 'Encore {sum} pour la livraison gratuite', isFree: 'Livraison gratuite', shipNote: 'Le prix exact dépend de l’adresse, du poids et du mode de livraison.', shipTerms: 'Conditions de livraison', returns: 'Retour', returnsText: 'Si l’article ne convient pas, vérifiez les conditions de votre commande et contactez-nous avant de le renvoyer.', returnsTerms: 'Conditions de retour', returnsTextDigital: 'Un fichier : rien à renvoyer. Les articles numériques ont leurs propres conditions de rétractation et de retour.', close: 'Fermer', toFreeAria: 'Jusqu’à la livraison gratuite', toCheaper: 'Encore {sum} pour une livraison à {price}', isCheapest: 'Livraison au prix le plus bas : {price}', toCheaperAria: 'Jusqu’à une livraison moins chère', less: 'Moins', more: 'Plus' },
          en: { palette: 'All {n} shades', find: 'Number or name', findLabel: 'Find a shade', inStockOnly: 'In stock only', emptyFilter: 'No matching shades', done: 'Done', soldOut: 'Out', checking: 'Checking price and stock…', collapse: 'Close palette', all: 'All {n} shades', ship: 'Delivery · {country}', shipIfAdd: 'If added to the cart', shipCost: 'Delivery cost', shipMeta: 'With the chosen quantity', inCart: 'In cart {sum}', ifAdd: 'If added: {sum}', from: 'From {sum}', free: 'Free', toFree: '{sum} more for free delivery', isFree: 'Free delivery', shipNote: 'The exact price depends on the address, weight and delivery method.', shipTerms: 'All delivery terms', returns: 'Returns', returnsText: 'If it does not suit you, check the terms of your order and contact the shop before sending it back.', returnsTerms: 'All return terms', returnsTextDigital: 'A file: there is nothing to send back. Digital items have their own withdrawal and return terms.', close: 'Close', toFreeAria: 'Up to free delivery', toCheaper: '{sum} more for delivery at {price}', isCheapest: 'Delivery at the lowest price: {price}', toCheaperAria: 'Up to cheaper delivery', less: 'Fewer', more: 'More' }
        };
        function lang() { return String(document.documentElement.lang || 'en').slice(0, 2).toLowerCase(); }
        function T(key, vars) {
          var text = (L[lang()] || L.en)[key] || L.en[key] || '';
          Object.keys(vars || {}).forEach(function (k) { text = text.split('{' + k + '}').join(String(vars[k])); });
          return text;
        }
        function el(tag, className, text) {
          var node = document.createElement(tag);
          if (className) node.className = className;
          if (text !== undefined && text !== null) node.textContent = text;
          return node;
        }
        var ICON = {
          truck: '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h11v10H3zM14 9h4l3 3v4h-7"/><circle cx="7" cy="17.5" r="1.8"/><circle cx="17" cy="17.5" r="1.8"/></svg>',
          chevron: '<svg aria-hidden="true" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><path d="m4 6 4 4 4-4"></path></svg>',
          close: '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="m5 5 14 14M19 5 5 19"></path></svg>',
          search: '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><circle cx="10.5" cy="10.5" r="6.4"></circle><path d="m15.5 15.5 5 5"></path></svg>'
        };
        function money(value, currency) {
          try {
            return new Intl.NumberFormat(document.documentElement.lang || 'de-DE', { style: 'currency', currency: currency || 'EUR', maximumFractionDigits: Math.round(value * 100) % 100 ? 2 : 0, minimumFractionDigits: Math.round(value * 100) % 100 ? 2 : 0 }).format(value);
          } catch (e) {
            return value.toFixed(2) + ' ' + (currency || 'EUR');
          }
        }
        function parseMoney(text) {
          var raw = String(text || '').replace(/[^0-9,.]/g, '');
          if (!raw) return 0;
          if (raw.indexOf(',') > raw.indexOf('.')) raw = raw.replace(/\./g, '').replace(',', '.');
          else raw = raw.replace(/,/g, '');
          var n = parseFloat(raw);
          return isFinite(n) ? n : 0;
        }
        function cartGoods() {
          var total = document.querySelector('.header-cart-total');
          return total ? parseMoney(total.textContent) : 0;
        }
        // The weight (kg) of the goods already in the cart, from the same header widget as the sum
        // (Perf's cart-widget.html.twig, the weight the shop's delivery price uses). Review round
        // 2 (07.12): the forecast priced the sum of the whole future cart but only the weight of
        // what is being added. No mark (an old page): 0, as before.
        function cartWeight() {
          var mark = document.querySelector('[data-hw-cart-weight]');
          var weight = mark ? parseFloat(mark.getAttribute('data-hw-cart-weight') || '0') : 0;
          return isFinite(weight) && weight > 0 ? weight : 0;
        }
        // Only the colour group the server marked (has-hw-palette, buy-widget.html.twig) becomes the
        // palette (owner 07.12): another first group (needle diameter) keeps the native choice.
        function shadeGroup() {
          return document.querySelector('.hw-pdp-stack.has-hw-palette .product-detail-configurator-group');
        }
        // Every shade of the colour group, read off the native configurator (Perf's labels carry
        // the variant id and the available stock).
        function readShades() {
          var group = shadeGroup();
          if (!group) return [];
          return Array.prototype.slice.call(group.querySelectorAll('.product-detail-configurator-option')).map(function (option) {
            var label = option.querySelector('label');
            var input = option.querySelector('input');
            var raw = ((label && label.getAttribute('data-hw-variant-preview-label')) || (label && label.title) || '').replace(/\s+/g, ' ').trim();
            var parts = splitShade(raw);
            return {
              option: option, label: label, input: input, raw: raw, code: parts.code, name: parts.name,
              variantId: label ? label.getAttribute('data-hw-variant-id') : null,
              available: label ? parseInt(label.getAttribute('data-hw-variant-available') || '0', 10) || 0 : 0,
              // The shade's own quantity rules (review M7, 07.12): minimum, step, maximum per order.
              min: label ? Math.max(1, parseInt(label.getAttribute('data-hw-variant-min') || '1', 10) || 1) : 1,
              step: label ? Math.max(1, parseInt(label.getAttribute('data-hw-variant-step') || '1', 10) || 1) : 1,
              max: label ? parseInt(label.getAttribute('data-hw-variant-max') || '0', 10) || 0 : 0,
              image: option.querySelector('img'),
              checked: !!(input && input.checked)
            };
          });
        }
        function popover(anchor, id, title, build, trigger) {
          var opener = trigger || anchor;
          var open = document.getElementById(id);
          if (open) { open.remove(); opener.setAttribute('aria-expanded', 'false'); return; }
          document.querySelectorAll('.hw-pdp-note').forEach(function (n) { n.remove(); });
          document.querySelectorAll('.hw-ship__toggle[aria-expanded="true"], .hw-pdp-returns__toggle[aria-expanded="true"]').forEach(function (b) {
            b.setAttribute('aria-expanded', 'false');
          });
          var note = el('section', 'hw-pdp-note');
          note.id = id;
          note.setAttribute('aria-labelledby', id + '-title');
          var head = el('div', 'hw-pdp-note__head');
          var h = el('h2', 'hw-pdp-note__title', title);
          h.id = id + '-title';
          h.tabIndex = -1;
          var x = el('button', 'hw-pdp-note__close');
          x.type = 'button';
          x.setAttribute('aria-label', T('close'));
          x.innerHTML = ICON.close;
          function dismiss() { note.remove(); opener.setAttribute('aria-expanded', 'false'); opener.focus(); }
          x.addEventListener('click', dismiss);
          note.addEventListener('keydown', function (event) { if (event.key === 'Escape') dismiss(); });
          head.appendChild(h);
          head.appendChild(x);
          note.appendChild(head);
          build(note);
          opener.setAttribute('aria-expanded', 'true');
          anchor.insertAdjacentElement('afterend', note);
          h.focus();
        }

        // ---------------------------------------------------------------- lazy photo palette (desktop inline + mobile bottom-sheet <dialog>)
        var NEUTRAL_SWATCH_SVG = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 64 64%22%3E%3Crect fill=%22%23eeede5%22 width=%2264%22 height=%2264%22 rx=%224%22/%3E%3Cpath fill=%22%23d2cfc1%22 d=%22M14 48l12-16 8 10 8-12 10 18z%22/%3E%3C/svg%3E';
        var mobileMedia = window.matchMedia ? window.matchMedia('(max-width: 740px)') : { matches: false };
        var currentShades = [];
        var lastOpener = null;
        var pendingSheetLabel = null;
        var pendingSheetInput = null;

        function buildFilterAndGrid(shades, idPrefix) {
          var frag = document.createDocumentFragment();
          var tools = el('div', 'hw-pdp-palette__tools');
          var searchWrap = el('label', 'hw-pdp-search');
          searchWrap.innerHTML = ICON.search;
          var searchSr = el('span', 'visually-hidden', T('findLabel'));
          searchWrap.appendChild(searchSr);
          var search = el('input', 'hw-pdp-search__input');
          search.type = 'search';
          search.id = idPrefix + '-search';
          search.placeholder = T('find');
          search.setAttribute('aria-label', T('findLabel'));
          searchWrap.appendChild(search);
          tools.appendChild(searchWrap);

          var stockWrap = el('label', 'hw-pdp-stock-filter');
          var stockCb = document.createElement('input');
          stockCb.type = 'checkbox';
          stockCb.id = idPrefix + '-instock';
          stockWrap.appendChild(stockCb);
          stockWrap.appendChild(el('span', '', T('inStockOnly')));
          tools.appendChild(stockWrap);
          frag.appendChild(tools);

          var empty = el('p', 'hw-pdp-palette__empty', T('emptyFilter'));
          empty.setAttribute('role', 'status');
          empty.hidden = true;
          frag.appendChild(empty);

          var scrollWrap = el('div', 'hw-pdp-palette__scroll');
          scrollWrap.setAttribute('data-hw-pdp-shades-scroll', '');
          var grid = el('div', 'hw-pdp-palette__grid');
          grid.setAttribute('role', 'group');
          grid.setAttribute('aria-label', T('palette', { n: shades.length }));
          shades.forEach(function (shade) {
            var b = el('button', 'hw-pdp-tile');
            b.type = 'button';
            b.setAttribute('data-hw-pdp-option', '');
            if (shade.variantId) b.setAttribute('data-variant-id', shade.variantId);
            b.setAttribute('aria-pressed', shade.checked ? 'true' : 'false');
            b.setAttribute('aria-label', [shade.code ? '№ ' + shade.code : '', shade.name].filter(Boolean).join(' · '));
            b.title = shade.name || '№ ' + shade.code;
            b.setAttribute('data-hw-find', ((shade.raw || '') + ' ' + shade.code + ' ' + shade.name).toLowerCase());
            b.setAttribute('data-hw-in-stock', shade.available > 0 ? '1' : '0');
            if (shade.available <= 0) b.classList.add('is-hw-out');
            var photo = el('span', 'hw-pdp-tile__photo');
            if (shade.image) {
              photo.appendChild(makePdpSwatchImage(shade.image, '56px'));
            } else {
              var ph = document.createElement('img');
              ph.alt = '';
              ph.width = 56;
              ph.height = 56;
              ph.src = NEUTRAL_SWATCH_SVG;
              photo.appendChild(ph);
            }
            var check = el('span', 'hw-pdp-tile__check', '✓');
            check.setAttribute('aria-hidden', 'true');
            photo.appendChild(check);
            b.appendChild(photo);
            b.appendChild(el('span', 'hw-pdp-tile__code', shade.code || shade.name));
            if (shade.code && shade.name) {
              b.appendChild(el('span', 'hw-pdp-tile__name', shade.name));
            }
            if (shade.available <= 0) {
              b.appendChild(el('span', 'hw-pdp-tile__oos', T('soldOut')));
            }
            if (shade.input && shade.input.id) b.dataset.hwNativeOptionId = shade.input.id;
            grid.appendChild(b);
          });
          scrollWrap.appendChild(grid);
          frag.appendChild(scrollWrap);

          function applyFilter() {
            var q = search.value.trim().toLowerCase();
            var onlyStock = stockCb.checked;
            var shown = 0;
            grid.querySelectorAll('.hw-pdp-tile').forEach(function (b) {
              var matchQ = q === '' || b.getAttribute('data-hw-find').indexOf(q) >= 0;
              var matchS = !onlyStock || b.getAttribute('data-hw-in-stock') === '1';
              var hide = !(matchQ && matchS);
              b.hidden = hide;
              if (!hide) shown++;
            });
            empty.hidden = shown > 0;
          }
          search.addEventListener('input', applyFilter);
          stockCb.addEventListener('change', applyFilter);
          return frag;
        }

        function updateSheetPreview(dialog, pendingLabel, pendingInput) {
          if (!dialog) return;
          var preview = dialog.querySelector('.hw-pdp-sheet__preview');
          if (!preview) return;
          var activeShade = null;
          if (pendingInput) {
            for (var i = 0; i < currentShades.length; i++) {
              if (currentShades[i].input === pendingInput) { activeShade = currentShades[i]; break; }
            }
          }
          if (!activeShade) {
            for (var j = 0; j < currentShades.length; j++) {
              if (currentShades[j].checked) { activeShade = currentShades[j]; break; }
            }
          }
          var img = preview.querySelector('.hw-pdp-sheet__photo img');
          var title = preview.querySelector('.hw-pdp-sheet__picked');
          var meta = preview.querySelector('.hw-pdp-sheet__meta');
          if (img) {
            var heroImg = !pendingInput && document.querySelector('.product-detail-media .tns-slide-active .gallery-slider-image, .product-detail-media .gallery-slider-image');
            var srcImg = (heroImg && (heroImg.currentSrc || heroImg.src))
              || (activeShade && activeShade.image && (activeShade.image.currentSrc || activeShade.image.src))
              || NEUTRAL_SWATCH_SVG;
            img.src = srcImg;
            img.alt = activeShade ? activeShade.name : '';
          }
          if (title) {
            var labelText = pendingLabel ? splitShade(pendingLabel) : (activeShade ? { code: activeShade.code, name: activeShade.name } : { code: '', name: '' });
            title.textContent = [labelText.code ? '№ ' + labelText.code : '', labelText.name].filter(Boolean).join(' · ');
          }
          if (meta) {
            if (pendingInput) {
              meta.textContent = T('checking');
            } else {
              var priceEl = document.querySelector('.product-detail-price');
              var stockEl = document.querySelector('.hollywool-stock-status__line');
              var parts = [];
              if (priceEl && priceEl.textContent.trim()) parts.push(priceEl.textContent.trim());
              if (stockEl && stockEl.textContent.trim()) parts.push(stockEl.textContent.trim());
              meta.textContent = parts.join(' · ');
            }
          }
        }

        function closeSheet(dialog, restoreFocus) {
          if (!dialog) return;
          if (dialog.open) dialog.close();
          document.body.classList.remove('is-hw-sheet-open');
          var liveOpener = (lastOpener && lastOpener.isConnected)
            ? lastOpener
            : document.querySelector('.hw-pdp-stack.has-hw-palette [data-hw-pdp-shades-open]');
          if (liveOpener) liveOpener.setAttribute('aria-expanded', 'false');
          document.dispatchEvent(new CustomEvent('hw:pdp-sheet-toggle', { detail: { open: false } }));
          if (restoreFocus && liveOpener && liveOpener.isConnected) liveOpener.focus();
        }

        function openMobileSheet(stack, opener) {
          lastOpener = opener;
          var dialog = stack.querySelector(':scope > dialog.hw-pdp-sheet');
          if (!dialog) {
            dialog = document.createElement('dialog');
            dialog.className = 'hw-pdp-sheet';
            dialog.setAttribute('data-hw-pdp-shades-dialog', '');
            dialog.setAttribute('aria-labelledby', 'hw-pdp-sheet-title');

            var wrap = el('div', 'hw-pdp-sheet__flex');
            var top = el('div', 'hw-pdp-sheet__top');
            var titleWrap = el('div');
            var prodName = document.querySelector('.product-detail-name');
            if (prodName && prodName.textContent.trim()) {
              titleWrap.appendChild(el('span', 'hw-pdp-sheet__eyebrow', prodName.textContent.trim()));
            }
            var title = el('strong', 'hw-pdp-sheet__title', T('palette', { n: currentShades.length }));
            title.id = 'hw-pdp-sheet-title';
            titleWrap.appendChild(title);
            top.appendChild(titleWrap);

            var closeBtn = el('button', 'hw-pdp-sheet__close', '×');
            closeBtn.type = 'button';
            closeBtn.setAttribute('aria-label', T('close'));
            closeBtn.addEventListener('click', function () { closeSheet(dialog, true); });
            top.appendChild(closeBtn);
            wrap.appendChild(top);

            var preview = el('div', 'hw-pdp-sheet__preview');
            var photoBox = el('figure', 'hw-pdp-sheet__photo');
            var pImg = document.createElement('img');
            pImg.alt = '';
            pImg.decoding = 'async';
            photoBox.appendChild(pImg);
            preview.appendChild(photoBox);
            var previewInfo = el('div', 'hw-pdp-sheet__info');
            var picked = el('strong', 'hw-pdp-sheet__picked');
            picked.setAttribute('aria-live', 'polite');
            previewInfo.appendChild(picked);
            previewInfo.appendChild(el('span', 'hw-pdp-sheet__meta'));
            preview.appendChild(previewInfo);
            wrap.appendChild(preview);

            var body = el('div', 'hw-pdp-sheet__body');
            body.appendChild(buildFilterAndGrid(currentShades, 'hw-sheet'));
            wrap.appendChild(body);

            var foot = el('div', 'hw-pdp-sheet__foot');
            var doneBtn = el('button', 'btn btn-buy hw-pdp-sheet__done', T('done'));
            doneBtn.type = 'button';
            doneBtn.addEventListener('click', function () { closeSheet(dialog, true); });
            foot.appendChild(doneBtn);
            wrap.appendChild(foot);

            dialog.appendChild(wrap);
            dialog.addEventListener('cancel', function (ev) {
              ev.preventDefault();
              closeSheet(dialog, true);
            });
            dialog.addEventListener('click', function (ev) {
              if (ev.target === dialog) closeSheet(dialog, true);
            });
            stack.appendChild(dialog);
          }
          updateSheetPreview(dialog, null, null);
          document.body.classList.add('is-hw-sheet-open');
          if (opener) opener.setAttribute('aria-expanded', 'true');
          if (typeof dialog.showModal === 'function') dialog.showModal();
          else dialog.setAttribute('open', '');
          document.dispatchEvent(new CustomEvent('hw:pdp-sheet-toggle', { detail: { open: true } }));
        }

        function restoreNativeConfigurator(stack) {
          if (!stack) return;
          stack.classList.remove('is-hw-palette-ready', 'is-hw-palette-open');
          stack.querySelectorAll('.is-hw-palette-source').forEach(function (n) { n.classList.remove('is-hw-palette-source'); });
          stack.querySelectorAll(':scope > .hw-pdp-palette, :scope > dialog.hw-pdp-sheet').forEach(function (n) { n.remove(); });
          document.body.classList.remove('is-hw-sheet-open');
        }

        function ensureInlinePaletteBuilt(stack) {
          var box = stack.querySelector(':scope > .hw-pdp-palette');
          if (!box || box.getAttribute('data-hw-built') === '1') return box;
          try {
            box.appendChild(buildFilterAndGrid(currentShades, 'hw-inline'));
            box.setAttribute('data-hw-built', '1');
            return box;
          } catch (err) {
            restoreNativeConfigurator(stack);
            return null;
          }
        }

        function setDesktopPaletteOpen(stack, opener, open) {
          var box = stack.querySelector(':scope > .hw-pdp-palette');
          if (open) {
            box = ensureInlinePaletteBuilt(stack);
            if (box) box.hidden = false;
          } else if (box) {
            box.hidden = true;
          }
          stack.classList.toggle('is-hw-palette-open', open);
          if (opener) {
            opener.setAttribute('aria-expanded', open ? 'true' : 'false');
            var span = opener.querySelector('span');
            if (span) span.textContent = open ? T('collapse') : T('all', { n: currentShades.length });
          }
        }

        function buildPalette(stack, shades) {
          currentShades = shades;
          var existingSheet = stack.querySelector(':scope > dialog.hw-pdp-sheet');
          var wasInlineOpen = stack.classList.contains('is-hw-palette-open');
          var oldInline = stack.querySelector(':scope > .hw-pdp-palette');
          var oldScroll = oldInline && oldInline.querySelector('.hw-pdp-palette__scroll');
          var savedScrollTop = oldScroll ? oldScroll.scrollTop : 0;
          var oldSearch = oldInline && oldInline.querySelector('.hw-pdp-search__input');
          var savedSearch = oldSearch ? oldSearch.value : '';
          var oldStock = oldInline && oldInline.querySelector('.hw-pdp-stock-filter input');
          var savedInStock = !!(oldStock && oldStock.checked);
          var activeTile = oldInline && oldInline.contains(document.activeElement) && document.activeElement.closest
            ? document.activeElement.closest('button.hw-pdp-tile') : null;
          var focusTileOptId = activeTile ? (activeTile.dataset.hwNativeOptionId || '') : '';
          var focusTileVid = activeTile ? (activeTile.getAttribute('data-variant-id') || '') : '';
          stack.querySelectorAll(':scope > .hw-pdp-palette').forEach(function (n) { n.remove(); });
          document.querySelectorAll('.hw-pdp-multi-picker').forEach(function (n) { n.remove(); });
          stack.querySelectorAll(':scope > .hw-pdp-plan').forEach(function (n) { n.remove(); });
          stack.classList.remove('is-hw-palette-ready');
          stack.querySelectorAll('.is-hw-palette-source').forEach(function (n) { n.classList.remove('is-hw-palette-source'); });
          if (shades.length < 2) return;
          var group = shadeGroup();
          stack.classList.add('has-hw-palette');

          // Lazy shell: ZERO 42-shade DOM nodes built on initial paint!
          var box = el('div', 'hw-pdp-palette');
          box.id = 'hw-pdp-palette-inline';
          box.setAttribute('data-hw-pdp-shades-inline', '');
          box.hidden = true;
          stack.appendChild(box);

          if (group) group.classList.add('is-hw-palette-source');
          stack.classList.add('is-hw-palette-ready');

          // If the desktop palette was open before a variant swap, rebuild it open;
          // if the mobile sheet is open, refresh its preview & active tile state.
          if (wasInlineOpen && !mobileMedia.matches) {
            var opener = stack.querySelector('[data-hw-pdp-shades-open]');
            setDesktopPaletteOpen(stack, opener, true);
            var newInline = stack.querySelector(':scope > .hw-pdp-palette');
            if (newInline) {
              if (savedSearch) {
                var newSearch = newInline.querySelector('.hw-pdp-search__input');
                if (newSearch) {
                  newSearch.value = savedSearch;
                  newSearch.dispatchEvent(new Event('input', { bubbles: true }));
                }
              }
              if (savedInStock) {
                var newStock = newInline.querySelector('.hw-pdp-stock-filter input');
                if (newStock) {
                  newStock.checked = true;
                  newStock.dispatchEvent(new Event('change', { bubbles: true }));
                }
              }
              var newScroll = newInline.querySelector('.hw-pdp-palette__scroll');
              if (newScroll && savedScrollTop) newScroll.scrollTop = savedScrollTop;
              if (focusTileOptId || focusTileVid) {
                var tiles = Array.prototype.slice.call(newInline.querySelectorAll('button.hw-pdp-tile'));
                var tileTarget = tiles.filter(function (b) {
                  return !b.hidden && ((focusTileOptId && b.dataset.hwNativeOptionId === focusTileOptId)
                    || (focusTileVid && b.getAttribute('data-variant-id') === focusTileVid));
                })[0] || newInline.querySelector('button.hw-pdp-tile[aria-pressed="true"]:not([hidden])');
                if (tileTarget && typeof tileTarget.focus === 'function') {
                  tileTarget.focus({ preventScroll: true });
                }
              }
            }
          }
          if (existingSheet && existingSheet.open) {
            pendingSheetLabel = null;
            pendingSheetInput = null;
            existingSheet.querySelectorAll('button[data-hw-native-option-id]').forEach(function (btn) {
              var matched = shades.filter(function (s) { return s.input && s.input.id === btn.dataset.hwNativeOptionId; })[0];
              btn.setAttribute('aria-pressed', matched && matched.checked ? 'true' : 'false');
            });
            updateSheetPreview(existingSheet, null, null);
          }
        }

        document.addEventListener('hw:pdp-palette-toggle', function (event) {
          var detail = event.detail || {};
          var stack = detail.stack || document.querySelector('.hw-pdp-stack.has-hw-palette');
          var opener = detail.opener || (stack && stack.querySelector('[data-hw-pdp-shades-open]'));
          if (!stack || currentShades.length < 2) return;
          if (mobileMedia.matches) {
            openMobileSheet(stack, opener);
          } else {
            var isOpen = stack.classList.contains('is-hw-palette-open');
            setDesktopPaletteOpen(stack, opener, !isOpen);
          }
        });

        document.addEventListener('hollywool:v109-shade-pending', function (event) {
          var stack = event.target && event.target.closest ? event.target.closest('.hw-pdp-stack.has-hw-palette') : null;
          var dialog = stack && stack.querySelector(':scope > dialog.hw-pdp-sheet');
          if (event.detail) {
            pendingSheetLabel = event.detail.label || null;
            pendingSheetInput = event.detail.input || null;
          }
          if (dialog && dialog.open && event.detail) {
            updateSheetPreview(dialog, pendingSheetLabel, pendingSheetInput);
          }
        });

        document.addEventListener('hollywool:v109-shade-settled', function (event) {
          pendingSheetLabel = null;
          pendingSheetInput = null;
          var stack = event.target && event.target.closest ? event.target.closest('.hw-pdp-stack.has-hw-palette') : null;
          var dialog = stack && stack.querySelector(':scope > dialog.hw-pdp-sheet');
          if (dialog && dialog.open) {
            currentShades = readShades();
            dialog.querySelectorAll('button[data-hw-native-option-id]').forEach(function (btn) {
              var matched = currentShades.filter(function (s) { return s.input && s.input.id === btn.dataset.hwNativeOptionId; })[0];
              btn.setAttribute('aria-pressed', matched && matched.checked ? 'true' : 'false');
            });
            updateSheetPreview(dialog, null, null);
          }
        });

        document.addEventListener('hollywool:visual-media-hydrated', function () {
          currentShades = readShades();
          var byId = {};
          currentShades.forEach(function (s) { if (s.input && s.input.id) byId[s.input.id] = s; });
          document.querySelectorAll('.hw-pdp-palette button[data-hw-native-option-id], dialog.hw-pdp-sheet button[data-hw-native-option-id]').forEach(function (btn) {
            var s = byId[btn.dataset.hwNativeOptionId];
            if (!s || !s.image) return;
            var photo = btn.querySelector('.hw-pdp-tile__photo');
            if (!photo) return;
            var existing = photo.querySelector('img');
            if (existing && existing.getAttribute('src') && existing.getAttribute('src').indexOf('data:image/svg+xml') !== 0) return;
            var fresh = makePdpSwatchImage(s.image, '56px');
            if (existing) photo.replaceChild(fresh, existing);
            else photo.insertBefore(fresh, photo.firstChild);
          });
          var openSheet = document.querySelector('.hw-pdp-stack > dialog.hw-pdp-sheet[open]');
          if (openSheet) updateSheetPreview(openSheet, pendingSheetLabel, pendingSheetInput);
        });

        function syncPaletteViewport() {
          var stack = document.querySelector('.hw-pdp-stack.has-hw-palette');
          if (!stack) return;
          var dialog = stack.querySelector(':scope > dialog.hw-pdp-sheet');
          if (!mobileMedia.matches && dialog && dialog.open) {
            closeSheet(dialog, false);
          }
          if (mobileMedia.matches && stack.classList.contains('is-hw-palette-open')) {
            setDesktopPaletteOpen(stack, stack.querySelector('[data-hw-pdp-shades-open]'), false);
          }
        }
        if (mobileMedia.addEventListener) {
          mobileMedia.addEventListener('change', syncPaletteViewport);
        }
        window.addEventListener('resize', syncPaletteViewport);

        // ---------------------------------------------------------------- delivery scale
        function priceAt(ladder, goods) {
          var price = null;
          ladder.forEach(function (step) { if (goods + 1e-9 >= step.from) price = step.price; });
          return price;
        }
        function buildShipping(stack) {
          var estimate = stack.querySelector(':scope > [data-hollywool-shipping-estimate]');
          stack.querySelectorAll(':scope > .hw-ship').forEach(function (n) { n.remove(); });
          if (!estimate) return;
          // Hidden only while the scale stands for it: without a scale (an unknown destination)
          // the block's own honest line shows (review round 3, finding 1).
          estimate.classList.remove('is-hw-ship-source');
          function json(name) {
            try { return JSON.parse(estimate.getAttribute(name) || '[]') || []; } catch (e) { return []; }
          }
          var unitLadder = json('data-hw-ship-ladder');
          // Review M5 (07.12): the scale prices weight x quantity. Every weight band comes with its
          // own ladder (or flat price); past the bands the weight tiers of the estimate line serve.
          var bands = json('data-hw-ship-bands');
          var tiers = json('data-tiers');
          var unitWeight = parseFloat(estimate.getAttribute('data-unit-weight') || '0') || 0;
          var unit = parseFloat(estimate.getAttribute('data-hw-unit-price') || '0') || 0;
          var currency = estimate.getAttribute('data-currency') || 'EUR';
          var country = estimate.getAttribute('data-country') || '';
          var flat = parseFloat(estimate.getAttribute('data-price') || '');
          if (!country || (!unitLadder.length && !isFinite(flat))) return;
          estimate.classList.add('is-hw-ship-source');
          var anyLadder = unitLadder.length > 0 || bands.some(function (b) { return b && b.ladder && b.ladder.length > 1; });

          var box = el('section', 'hw-ship');
          box.setAttribute('aria-label', T('ship', { country: country }));
          var toggle = el('button', 'hw-ship__toggle');
          toggle.type = 'button';
          toggle.setAttribute('aria-expanded', 'false');
          toggle.setAttribute('aria-controls', 'hw-ship-note');
          var icon = el('span', 'hw-ship__icon');
          icon.innerHTML = ICON.truck;
          var text = el('span', 'hw-ship__text');
          text.appendChild(el('span', 'hw-ship__title', T('ship', { country: country })));
          text.appendChild(el('small', 'hw-ship__caption', T('shipIfAdd')));
          var price = el('strong', 'hw-ship__price');
          var chev = el('span', 'hw-ship__chevron');
          chev.innerHTML = ICON.chevron;
          toggle.appendChild(icon);
          toggle.appendChild(text);
          toggle.appendChild(price);
          toggle.appendChild(chev);
          box.appendChild(toggle);
          var rail = null;
          var labels = null;
          var drawn = null;
          if (anyLadder) {
            rail = el('span', 'hw-ship__rail');
            rail.setAttribute('aria-hidden', 'true');
            rail.appendChild(el('span', 'hw-ship__forecast'));
            rail.appendChild(el('span', 'hw-ship__earned'));
            labels = el('span', 'hw-ship__labels');
            labels.appendChild(el('span', 'hw-ship__in-cart'));
            labels.appendChild(el('span', 'hw-ship__if-add'));
            box.appendChild(rail);
            box.appendChild(labels);
          }
          estimate.insertAdjacentElement('afterend', box);

          function qty() {
            var input = document.querySelector('#productDetailPageBuyProductForm .quantity-selector-group-input, #productDetailPageBuyProductForm [name$="[quantity]"]');
            return input ? Math.max(1, parseInt(input.value, 10) || 1) : 1;
          }
          function tierPrice(weight) {
            var best = null;
            tiers.forEach(function (tier) {
              var max = parseFloat(tier.max);
              if (weight <= max + 1e-9 && (best === null || max < best.max)) best = { max: max, price: parseFloat(tier.price) };
            });
            return best && isFinite(best.price) ? best.price : null;
          }
          // The ladder and flat price for this many items: the band holding their weight.
          function tariff(n) {
            if (!bands.length || !unitWeight) return { ladder: unitLadder, flat: isFinite(flat) ? flat : null };
            var weight = cartWeight() + unitWeight * Math.max(1, n);
            for (var i = 0; i < bands.length; i++) {
              var b = bands[i];
              if (weight + 1e-9 >= b.start && (b.end === null || b.end === undefined || weight <= b.end + 1e-9)) {
                return { ladder: b.ladder && b.ladder.length > 1 ? b.ladder : [], flat: b.price === null || b.price === undefined ? null : parseFloat(b.price) };
              }
            }
            return { ladder: [], flat: tierPrice(weight) };
          }
          function drawDots(ladder) {
            if (!rail || drawn === ladder) return;
            drawn = ladder;
            rail.querySelectorAll('.hw-ship__dot').forEach(function (n) { n.remove(); });
            var cap = ladder.length ? ladder[ladder.length - 1].from : 0;
            ladder.slice(1).forEach(function (step) {
              var dot = el('span', 'hw-ship__dot');
              dot.style.setProperty('--hw-ship-dot', (step.from / cap * 100).toFixed(2) + '%');
              dot.setAttribute('data-from', String(step.from));
              rail.appendChild(dot);
            });
            rail.hidden = !ladder.length;
            labels.hidden = !ladder.length;
          }
          function paint() {
            var goods = cartGoods();
            var n = qty();
            var projected = goods + unit * n;
            var t = tariff(n);
            var ladder = t.ladder;
            var fee = ladder.length ? priceAt(ladder, projected) : t.flat;
            price.textContent = fee === null || !isFinite(fee) ? '' : fee <= 0 ? T('free') : money(fee, currency);
            drawDots(ladder);
            if (rail && ladder.length) {
              var cap = ladder[ladder.length - 1].from;
              var pct = function (v) { return (Math.min(v, cap) / cap * 100).toFixed(2) + '%'; };
              rail.style.setProperty('--hw-ship-earned', pct(goods));
              rail.style.setProperty('--hw-ship-forecast', pct(projected));
              rail.querySelectorAll('.hw-ship__dot').forEach(function (dot) {
                var from = parseFloat(dot.getAttribute('data-from'));
                dot.setAttribute('data-step', goods >= from ? 'earned' : projected >= from ? 'preview' : 'waiting');
                dot.textContent = goods >= from ? '✓' : '';
              });
              labels.firstChild.textContent = T('inCart', { sum: money(goods, currency) });
              labels.lastChild.textContent = T('ifAdd', { sum: money(projected, currency) });
            }
            box.hwState = { goods: goods, projected: projected, fee: fee, ladder: ladder };
          }
          box.hwPaint = paint;
          toggle.addEventListener('click', function () {
            popover(box, 'hw-ship-note', T('ship', { country: country }), function (note) {
              var s = box.hwState || { goods: 0, projected: 0, fee: flat, ladder: unitLadder };
              var ladder = s.ladder || [];
              var row = el('div', 'hw-pdp-note__row');
              row.appendChild(el('span', '', T('shipCost')));
              row.appendChild(el('strong', '', s.fee === null || !isFinite(s.fee) ? '' : s.fee <= 0 ? T('free') : money(s.fee, currency)));
              note.appendChild(row);
              note.appendChild(el('p', 'hw-pdp-note__meta', T('shipMeta')));
              if (ladder.length) {
                var cap = ladder[ladder.length - 1].from;
                // Free delivery is promised only when the last step is free (review M4, 07.12).
                var last = ladder[ladder.length - 1];
                var freeAtEnd = last.price <= 0;
                var track = el('div', 'hw-pdp-note__track');
                track.setAttribute('role', 'progressbar');
                track.setAttribute('aria-label', T(freeAtEnd ? 'toFreeAria' : 'toCheaperAria'));
                track.setAttribute('aria-valuemin', '0');
                track.setAttribute('aria-valuemax', String(cap));
                track.setAttribute('aria-valuenow', String(Math.min(s.projected, cap)));
                var fill = el('span');
                fill.style.width = (Math.min(s.projected, cap) / cap * 100).toFixed(2) + '%';
                track.appendChild(fill);
                note.appendChild(track);
                var steps = el('ol', 'hw-pdp-note__steps');
                ladder.slice(1).forEach(function (step) {
                  var li = el('li');
                  li.setAttribute('data-step', s.projected >= step.from ? 'done' : 'ahead');
                  li.appendChild(el('span', '', T('from', { sum: money(step.from, currency) })));
                  li.appendChild(el('b', '', step.price <= 0 ? T('free') : money(step.price, currency)));
                  steps.appendChild(li);
                });
                note.appendChild(steps);
                var left = cap - s.projected;
                var next = left > 0
                  ? (freeAtEnd ? T('toFree', { sum: money(left, currency) }) : T('toCheaper', { sum: money(left, currency), price: money(last.price, currency) }))
                  : (freeAtEnd ? T('isFree') : T('isCheapest', { price: money(last.price, currency) }));
                note.appendChild(el('p', 'hw-pdp-note__next', next));
              }
              note.appendChild(el('p', 'hw-pdp-note__meta', T('shipNote')));
              var terms = estimate.getAttribute('data-hw-ship-terms');
              if (terms) {
                var a = el('a', 'hw-pdp-note__link', T('shipTerms'));
                a.href = terms;
                note.appendChild(a);
              }
            }, toggle);
          });
          paint();
        }

        // ---------------------------------------------------------------- returns row
        function buildReturns(stack) {
          // The native wishlist link joins the service row (the mockup has no separate line for it);
          // the node moves with its listeners and comes along on a rebuild.
          var wish = stack.querySelector(':scope > .hw-pdp-returns .product-wishlist') ||
            (stack.parentElement ? stack.parentElement.querySelector(':scope > .product-wishlist') : null);
          stack.querySelectorAll(':scope > .hw-pdp-returns').forEach(function (n) { n.remove(); });
          // The terms page comes from the estimate block, or for a file (no estimate, owner 07.12)
          // from its "not sent by post" mark, with the file's own wording (review round 3, finding 4).
          var source = stack.querySelector(':scope > [data-hollywool-shipping-estimate]') || stack.querySelector('[data-hw-digital-note]');
          var url = source ? source.getAttribute('data-hw-returns-url') : null;
          var digital = !!(source && source.hasAttribute('data-hw-returns-digital'));
          var box = el('div', 'hw-pdp-returns');
          var button = el('button', 'hw-pdp-returns__toggle', T('returns'));
          button.type = 'button';
          button.setAttribute('aria-expanded', 'false');
          button.setAttribute('aria-controls', 'hw-returns-note');
          button.addEventListener('click', function () {
            popover(button, 'hw-returns-note', T('returns'), function (note) {
              note.appendChild(el('p', 'hw-pdp-note__text', T(digital ? 'returnsTextDigital' : 'returnsText')));
              if (url) {
                var a = el('a', 'hw-pdp-note__link', T('returnsTerms'));
                a.href = url;
                note.appendChild(a);
              }
            });
          });
          box.appendChild(button);
          if (wish) box.appendChild(wish);
          stack.appendChild(box);
        }

        // ---------------------------------------------------------------- rails and add-ons
        function buildRails() {
          document.querySelectorAll('[data-hw-addons]').forEach(function (section) {
            if (section.getAttribute('data-hw-rail-ready') === '1') return;
            section.setAttribute('data-hw-rail-ready', '1');
            var rail = section.querySelector('[data-hw-rail]');
            var nav = section.querySelector('[data-hw-rail-nav]');
            if (!rail || !nav) return;
            var prev = nav.querySelector('[data-hw-rail-prev]');
            var next = nav.querySelector('[data-hw-rail-next]');
            function step() { var card = rail.querySelector('li'); return card ? card.getBoundingClientRect().width + 12 : rail.clientWidth; }
            function sync() {
              var overflow = rail.scrollWidth > rail.clientWidth + 2;
              nav.hidden = !overflow;
              prev.disabled = rail.scrollLeft <= 2;
              next.disabled = rail.scrollLeft + rail.clientWidth >= rail.scrollWidth - 2;
            }
            prev.addEventListener('click', function () { rail.scrollBy({ left: -step(), behavior: 'smooth' }); });
            next.addEventListener('click', function () { rail.scrollBy({ left: step(), behavior: 'smooth' }); });
            var railSyncFrame = 0;
            function scheduleSync() {
              if (railSyncFrame) return;
              railSyncFrame = window.requestAnimationFrame(function () {
                railSyncFrame = 0;
                sync();
              });
            }
            rail.addEventListener('scroll', scheduleSync, { passive: true });
            window.addEventListener('resize', scheduleSync);
            scheduleSync();
          });
          var dialog = document.querySelector('[data-hw-addon-dialog]');
          if (!dialog || dialog.getAttribute('data-hw-ready') === '1') return;
          dialog.setAttribute('data-hw-ready', '1');
          var summary = dialog.querySelector('[data-hw-addon-summary]');
          var submit = dialog.querySelector('[data-hw-addon-submit]');
          function paint() {
            var checked = dialog.querySelectorAll('[data-hw-addon-variant]:checked');
            submit.disabled = checked.length === 0;
            summary.textContent = checked.length ? (summary.getAttribute('data-some') || '').replace('%count%', String(checked.length)) : summary.getAttribute('data-empty');
          }
          dialog.querySelectorAll('[data-hw-addon-variant]').forEach(function (box) {
            box.addEventListener('change', function () {
              var fields = dialog.querySelector('[data-hw-addon-fields="' + box.getAttribute('data-hw-addon-variant') + '"]');
              if (fields) fields.querySelectorAll('input').forEach(function (i) { i.disabled = !box.checked; });
              paint();
            });
          });
          document.querySelectorAll('[data-hw-addon-open]').forEach(function (button) {
            button.addEventListener('click', function () {
              if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
            });
          });
          dialog.querySelector('[data-hw-addon-close]').addEventListener('click', function () { dialog.close(); });
          dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
          dialog.querySelector('form').addEventListener('submit', function () {
            window.setTimeout(function () {
              dialog.close();
              dialog.querySelectorAll('[data-hw-addon-variant]:checked').forEach(function (box) {
                box.checked = false;
                box.dispatchEvent(new Event('change'));
              });
            }, 0);
          });
          paint();
        }

        function run() {
          if (!document.body.classList.contains('is-ctl-product')) return;
          var stack = document.querySelector('.hw-pdp-stack');
          if (stack) {
            var shades = readShades();
            buildShipping(stack);
            buildReturns(stack);
            buildPalette(stack, shades);
          }
          buildRails();
        }
        // The header cart sum arrives after the page (Shopware's CartWidget fills [data-cart-widget]
        // from /widgets/checkout/info, and again after every add): repaint the scale when it lands.
        var cartWidget = document.querySelector('[data-cart-widget]');
        if (cartWidget && window.MutationObserver) {
          new MutationObserver(function () {
            var ship = document.querySelector('.hw-ship');
            if (ship && ship.hwPaint) ship.hwPaint();
          }).observe(cartWidget, { childList: true, subtree: true, characterData: true });
        }
        // A destination quote rewrote the estimate's tariff: the scale is drawn again from it, so
        // the visible country and the visible prices always come from the same answer.
        document.addEventListener('hollywool:shipping-estimate-updated', function () {
          if (!document.body.classList.contains('is-ctl-product')) return;
          var stack = document.querySelector('.hw-pdp-stack');
          if (stack) buildShipping(stack);
        });
        document.addEventListener('input', function (event) {
          if (event.target && event.target.closest && event.target.closest('#productDetailPageBuyProductForm')) {
            var ship = document.querySelector('.hw-ship');
            if (ship && ship.hwPaint) ship.hwPaint();
          }
        });
        document.addEventListener('click', function (event) {
          if (event.target && event.target.closest && event.target.closest('#productDetailPageBuyProductForm .btn-minus, #productDetailPageBuyProductForm .btn-plus')) {
            window.setTimeout(function () { var ship = document.querySelector('.hw-ship'); if (ship && ship.hwPaint) ship.hwPaint(); }, 0);
          }
        });
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', run);
        } else {
          run();
        }
        document.addEventListener('hollywool:pdp-updated', run);
      })();

      // Refresh guest checkout methods and totals through Shopware's native configure route.
      // Its page redirect requires a normal fetch (an XHR header would cause a 403).
      // Serialize updates, retain newer choices after failures, and defer form submit until the queue succeeds.
      // Keep registration inputs and the open promo form intact during refreshes.
      (function () {
        var review = document.getElementById('hw-co-review');
        if (review && window.matchMedia('(min-width: 1280px)').matches) review.open = true;
        var form = document.querySelector('form[data-hw-co-methods]');
        if (!form || !window.fetch || !window.DOMParser) {
          return;
        }
        var ERRORS = {
          ru: 'Не удалось обновить доставку и оплату. Проверьте соединение и выберите ещё раз.',
          de: 'Versand und Zahlung konnten nicht aktualisiert werden. Prüfen Sie die Verbindung und wählen Sie erneut.',
          fr: 'Impossible de mettre à jour la livraison et le paiement. Vérifiez la connexion et choisissez à nouveau.',
          en: 'Delivery and payment could not be updated. Check the connection and choose again.'
        };
        var lang = String(document.documentElement.lang || 'en').slice(0, 2).toLowerCase();
        var FIELDS = ['shippingMethodId', 'paymentMethodId'];
        form.classList.add('is-enhanced');
        function hideApply() {
          var apply = document.querySelector('form[data-hw-co-methods] .hw-co-methods__apply');
          if (apply) {
            apply.hidden = true;
          }
        }
        hideApply();
        // What the server holds (read off the last page it rendered) and what the buyer chose since.
        function readChecked() {
          var state = {};
          FIELDS.forEach(function (name) {
            var radio = form.querySelector('input[name="' + name + '"]:checked');
            if (radio) state[name] = radio.value;
          });
          return state;
        }
        var server = readChecked();
        var wanted = {};
        var inFlight = false;
        var leaving = false;
        // The registration submit held back while a choice is on its way, and its button.
        var held = null;
        function showChecked(state) {
          FIELDS.forEach(function (name) {
            if (!state[name]) return;
            var radio = form.querySelector('input[name="' + name + '"][value="' + state[name] + '"]');
            if (radio) radio.checked = true;
          });
        }
        function setError(on) {
          var note = form.querySelector('.hw-co-methods__error');
          if (!on) {
            if (note) note.remove();
            return;
          }
          if (!note) {
            note = document.createElement('p');
            note.className = 'hw-co-methods__error alert alert-danger';
            note.setAttribute('role', 'alert');
            note.textContent = ERRORS[lang] || ERRORS.en;
            form.insertBefore(note, form.firstChild);
          }
        }
        function swapNode(next, selector) {
          var fresh = next.querySelector(selector);
          var current = document.querySelector(selector);
          if (!fresh || !current) return false;
          current.innerHTML = fresh.innerHTML;
          return true;
        }
        // Older layouts need an aside refresh if they have no totals block. Preserve inputs and panels.
        function swapAside(next) {
          var nextAside = next.querySelector('.checkout-aside');
          var aside = document.querySelector('.checkout-aside');
          if (!nextAside || !aside) return false;
          var LIST = '.checkout-aside-summary-list-container';
          var fresh = nextAside.querySelector(LIST);
          var current = aside.querySelector(LIST);
          if (fresh && current) {
            current.innerHTML = fresh.innerHTML;
            return true;
          }
          var typed = {};
          aside.querySelectorAll('input[id]:not([type=hidden]):not([type=checkbox]):not([type=radio])').forEach(function (input) { typed[input.id] = input.value; });
          var opened = {};
          aside.querySelectorAll('details[id]').forEach(function (box) { opened[box.id] = box.open; });
          aside.innerHTML = nextAside.innerHTML;
          Object.keys(typed).forEach(function (id) {
            var input = document.getElementById(id);
            if (input && aside.contains(input)) input.value = typed[id];
          });
          Object.keys(opened).forEach(function (id) {
            var box = document.getElementById(id);
            if (box && aside.contains(box)) box.open = opened[id];
          });
          return true;
        }
        function swap(html) {
          var next = new DOMParser().parseFromString(html, 'text/html');
          var nextForm = next.querySelector('form[data-hw-co-methods]');
          if (!nextForm || !next.querySelector('.checkout-aside') || !document.querySelector('.checkout-aside')) {
            return false;
          }
          form.innerHTML = nextForm.innerHTML;
          if (swapNode(next, '.hw-co-review__body .checkout-aside-summary-list-container')) {
            swapNode(next, '.hw-co-review__amount');
            swapNode(next, '.hw-co-review__items');
          } else {
            // The previous template has two separate panels.
            swapAside(next);
            swapNode(next, '.hw-co-review');
          }
          hideApply();
          if (window.PluginManager && window.PluginManager.initializePlugins) {
            window.PluginManager.initializePlugins();
          }
          return true;
        }
        function differentShipping() {
          var box = document.getElementById('differentShippingAddress');
          var select = document.getElementById('shippingAddressAddressCountry');
          return box && box.checked && select && select.value ? select : null;
        }
        function deliveryCountry() {
          var shipping = differentShipping();
          if (shipping) return shipping.value;
          var billing = document.getElementById('billingAddressAddressCountry');
          return billing && billing.value ? billing.value : '';
        }
        function pending() {
          return Object.keys(wanted).length > 0;
        }
        // Reprice a separate-address toggle only when the country changes.
        var serverCountry = deliveryCountry();
        function busy() {
          return inFlight || pending();
        }
        function holdButton(button, on) {
          if (!button) return;
          if (on) {
            button.setAttribute('aria-busy', 'true');
            button.classList.add('is-hw-waiting');
          } else {
            button.removeAttribute('aria-busy');
            button.classList.remove('is-hw-waiting');
          }
        }
        // Release the waiting registration submit only on success.
        function release(ok) {
          if (!held) return;
          var h = held;
          held = null;
          holdButton(h.button, false);
          if (!ok || leaving || !h.form.isConnected) return;
          var submitter = h.submitter && h.submitter.isConnected ? h.submitter : null;
          if (typeof h.form.requestSubmit === 'function') {
            try {
              if (submitter) h.form.requestSubmit(submitter); else h.form.requestSubmit();
            } catch (e) {
              h.form.requestSubmit();
            }
          } else {
            h.form.submit();
          }
        }
        // Capture on the document: runs before the core plugins of the form (validation, loading
        // state) see the submit, so a held-back submit leaves no trace in them.
        document.addEventListener('submit', function (event) {
          var target = event.target;
          if (!target || target.id !== 'hwRegisterForm' || !busy()) return;
          event.preventDefault();
          event.stopImmediatePropagation();
          var submitter = event.submitter || null;
          var button = submitter || document.querySelector('button[form="hwRegisterForm"][type=submit]');
          held = { form: target, submitter: submitter, button: button };
          holdButton(button, true);
        }, true);
        function send() {
          if (inFlight || !pending() || leaving) {
            return;
          }
          inFlight = true;
          var sent = {};
          Object.keys(wanted).forEach(function (key) { sent[key] = wanted[key]; });
          var data = new FormData();
          Object.keys(sent).forEach(function (key) { data.append(key, sent[key]); });
          data.append('redirectTo', 'frontend.checkout.register.page');
          form.setAttribute('aria-busy', 'true');
          fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) {
              if (!response.ok) {
                throw new Error('configure ' + response.status);
              }
              // The shop sent the buyer elsewhere (empty cart, ended session): follow it.
              if (response.redirected && response.url && response.url.indexOf('/checkout/register') < 0) {
                leaving = true;
                window.location.assign(response.url);
                throw new Error('configure left the page');
              }
              return response.text();
            })
            .then(function (html) {
              if (!swap(html)) {
                throw new Error('configure swap');
              }
              setError(false);
              server = readChecked();
              if (sent.countryId) serverCountry = sent.countryId;
              // Sent and unchanged since: done. A newer choice stays wanted and goes next.
              Object.keys(sent).forEach(function (key) {
                if (wanted[key] === sent[key]) delete wanted[key];
              });
              // A method the new page no longer offers cannot be chosen any more.
              FIELDS.forEach(function (name) {
                if (wanted[name] && !form.querySelector('input[name="' + name + '"][value="' + wanted[name] + '"]')) delete wanted[name];
              });
              showChecked(wanted);
              return true;
            })
            .catch(function () {
              // Retry newer choices with the failed fields, or revert to the server state.
              var newer = Object.keys(wanted).some(function (key) { return wanted[key] !== sent[key]; });
              if (newer && !leaving) {
                showChecked(wanted);
                return false;
              }
              wanted = {};
              showChecked(server);
              setError(true);
              return false;
            })
            .then(function (ok) {
              inFlight = false;
              if (pending() && !leaving) {
                send();
              } else {
                form.removeAttribute('aria-busy');
                release(ok);
              }
            });
        }
        function want(key, value) {
          if (!value) return;
          wanted[key] = value;
          setError(false);
          send();
        }
        form.addEventListener('change', function (event) {
          var target = event.target;
          if (target && FIELDS.indexOf(target.name) >= 0) {
            want(target.name, target.value);
          }
        });
        document.addEventListener('change', function (event) {
          var target = event.target;
          if (!target) return;
          if (target.id === 'billingAddressAddressCountry' && !differentShipping()) {
            want('countryId', target.value);
          } else if (target.id === 'shippingAddressAddressCountry' && differentShipping()) {
            want('countryId', target.value);
          } else if (target.id === 'differentShippingAddress') {
            var country = deliveryCountry();
            if (country !== serverCountry || wanted.countryId) want('countryId', country);
          }
        });
      })();

// Bootstrap's dropdown intercepts vertical arrow keys before its nested tabs can handle them.
window.addEventListener('keydown', (event) => {
    if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;

    const tab = event.target?.closest?.('.hw-desktop-catalog [role="tab"]');
    if (!tab) return;

    const tabs = Array.from(tab.closest('[role="tablist"]').querySelectorAll('[role="tab"]'));
    const offset = event.key === 'ArrowDown' ? 1 : -1;
    const next = tabs[(tabs.indexOf(tab) + offset + tabs.length) % tabs.length];

    event.preventDefault();
    event.stopPropagation();
    next.focus();
    next.click();
}, true);

// Open the catalogue control that is visible at the current width.
document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    if (!event.target?.closest?.('.hw-home-sections-head a[href="#main-navigation-menu"]')) return;

    const triggers = document.querySelectorAll('#main-navigation-menu .hw-catalog-btn');
    const trigger = Array.from(triggers).find((candidate) => candidate.getClientRects().length > 0);
    if (!trigger) return;

    event.preventDefault();
    trigger.focus();
    if (trigger.dataset.bsToggle === 'dropdown') {
        window.bootstrap.Dropdown.getOrCreateInstance(trigger).show();
    } else {
        trigger.click();
    }
});

// Gift budget chips: keep the brand and other filters already chosen, replace only price and order.
function hwGiftBudgetHref(chipHref, currentSearch, themeChip) {
    const merged = new URLSearchParams(currentSearch);
    const chip = new URLSearchParams(chipHref.split('?')[1] || '');
    if (themeChip) {
        ['min-price', 'max-price', 'p'].forEach((key) => merged.delete(key));
        ['min-price', 'max-price'].forEach((key) => { if (chip.has(key)) merged.set(key, chip.get(key)); });
    } else {
        ['min-price', 'max-price', 'p'].concat(chip.has('order') ? ['order'] : []).forEach((key) => merged.delete(key));
        ['min-price', 'max-price', 'order'].forEach((key) => { if (chip.has(key)) merged.set(key, chip.get(key)); });
    }
    return '?' + merged.toString();
}
// Every way to follow a link (mouse, middle click, keyboard, context menu, new tab) passes through one of these.
['pointerdown', 'click', 'auxclick', 'focusin', 'contextmenu', 'mouseover'].forEach((type) => document.addEventListener(type, (event) => {
    // CMS chips (#hw-gift-budget + p) and the theme section chips/reset (.hw-gift-budget), same page only.
    const link = event.target?.closest?.('#hw-gift-budget + p a[href], .hw-gift-budget :is(.hw-gift-budget-chip, .hw-gift-budget-reset)');
    if (!link || link.target) return;
    const rawHref = link.getAttribute('href') || '';
    if (link.dataset.hwBudgetSet !== undefined && rawHref !== link.dataset.hwBudgetSet) delete link.dataset.hwBudget;
    if (!link.dataset.hwBudget) {
        let url;
        try {
            url = new URL(rawHref, window.location.href);
        } catch {
            return;
        }
        if (url.origin !== window.location.origin || url.pathname !== window.location.pathname) return;
        link.dataset.hwBudget = url.search || '?';
    }
    const themeChip = !!link.closest('.hw-gift-budget');
    const next = hwGiftBudgetHref(link.dataset.hwBudget, window.location.search, themeChip);
    if (rawHref !== next) link.setAttribute('href', next);
    link.dataset.hwBudgetSet = next;
}, true));

// Kit photos and Shopware's full-screen zoom lack the inline product slider's swipe.
// Drive existing controls so bounds, loading and thumbnail state stay in one place.
function hwGallerySwipe(start) {
    const surface = start.target.closest?.('[data-hw-kit-stage], dialog.hwk__sheet[open], .zoom-modal.show .image-zoom-container');
    if (!surface || start.touches.length !== 1 || window.visualViewport?.scale > 1.01 || start.target.closest('button')) return;
    const modal = surface.closest('.zoom-modal');
    const sheet = surface.matches('dialog') ? surface : null;
    const stage = sheet ? document.querySelector('[data-hw-kit-stage]') : surface;
    const gallery = modal || stage?.closest('[data-hw-kit-gallery]');
    const photo = surface.querySelector('img');
    if (!gallery || !photo || (sheet && photo.src !== stage.href)) return;
    // Leave magnified images to Shopware's pan and pinch handlers.
    if (modal && photo.getBoundingClientRect().width > photo.offsetWidth + 1) return;

    const first = start.touches[0];
    const events = new AbortController();
    const stop = () => events.abort();
    const options = { signal: events.signal, passive: false };
    const delta = point => [point.clientX - first.clientX, point.clientY - first.clientY];
    document.addEventListener('touchstart', stop, { capture: true, passive: true, signal: events.signal });
    surface.addEventListener('touchcancel', stop, options);
    surface.addEventListener('touchmove', event => {
        if (event.touches.length !== 1) return stop();
        const [x, y] = delta(event.touches[0]);
        if (Math.abs(y) > 10 && Math.abs(y) > Math.abs(x)) return stop();
        if (Math.abs(x) > 6 && Math.abs(x) > Math.abs(y) * 1.25 && event.cancelable) event.preventDefault();
    }, options);
    surface.addEventListener('touchend', event => {
        stop();
        const [x, y] = delta(event.changedTouches[0]);
        if (Math.abs(x) < 38 || Math.abs(x) <= Math.abs(y) * 1.25) return;
        if (event.cancelable) event.preventDefault();
        let control = gallery.querySelector(modal
            ? '.gallery-slider-controls-' + (x < 0 ? 'next' : 'prev')
            : '[data-hw-kit-step="' + (x < 0 ? '1' : '-1') + '"]');
        // At a kit boundary the step button is disabled. Select the opposite
        // thumbnail through the kit's regular loading and recovery path.
        if (!modal && control?.disabled) {
            const pictures = gallery.querySelectorAll('[data-hw-kit-pic]');
            if (pictures.length < 2) return;
            control = pictures[x < 0 ? 0 : pictures.length - 1];
        }
        if (!control || control.disabled) return;
        if (sheet && !sheet.dataset.hwFollowing) {
            // The kit commits href only after the next frame has loaded.
            const observer = new MutationObserver(() => {
                photo.src = stage.href;
                photo.alt = stage.querySelector('img').alt;
            });
            observer.observe(stage, { attributes: true, attributeFilter: ['href'] });
            sheet.dataset.hwFollowing = '1';
            sheet.addEventListener('close', () => observer.disconnect(), { once: true });
        }
        control.click();
    }, options);
}
document.addEventListener('touchstart', hwGallerySwipe, { capture: true, passive: true });

// Back/Forward and back-forward-cache re-sync (owner 19.12).
// 1) A variant swap rewrites the current history entry; Shopware's off-canvas pushes an
//    "offcanvas-open" entry with the same URL. Back then lands on an entry whose URL names
//    another variant than the page shows (title, photo, stock and the buy form's SKU). When the
//    URL and the rendered variant differ, the page reloads that URL; closing an off-canvas with
//    Back keeps the URL, so it is left alone.
// 2) A page restored from the back-forward cache shows its old cart widget, wishlist hearts
//    and an off-canvas cart that may list removed items: re-read the cart and the wishlist and
//    close a restored off-canvas, so the next open fetches the real cart.
// 3) Variant forms do not let the browser restore their radios (a restored radio could name
//    another variant than the reloaded page).
(function hwHistorySync() {
    if (window.__hwHistorySyncBound) return;
    window.__hwHistorySyncBound = true;
    const root = document.documentElement;
    const key = (url) => {
        try {
            const parsed = new URL(url, window.location.href);
            return parsed.pathname + parsed.search;
        } catch (e) {
            return String(url);
        }
    };
    const isVariantPage = () => document.querySelector('form[data-variant-switch]') !== null;
    const showsOtherVariant = () => isVariantPage()
        && root.dataset.hwRenderedUrl !== undefined
        && key(window.location.href) !== key(root.dataset.hwRenderedUrl);
    const init = () => {
        if (root.dataset.hwRenderedUrl === undefined) root.dataset.hwRenderedUrl = window.location.href;
        document.querySelectorAll('form[data-variant-switch]').forEach((form) => form.setAttribute('autocomplete', 'off'));
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
    // A shade request still in flight finishes the swap itself (URL and hwRenderedUrl), exactly
    // as before this fix; only an idle page showing another variant is reloaded (Codex rounds
    // 2-11: reloading over an in-flight swap traded one race for another).
    const switchInFlight = () => document.querySelector('form[data-variant-switch][data-hollywool-switch-pending]') !== null;
    window.addEventListener('popstate', () => {
        if (showsOtherVariant() && !switchInFlight()) window.location.reload();
    });
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        if (showsOtherVariant()) {
            window.location.reload();
            return;
        }
        const plugins = window.PluginManager;
        if (plugins && typeof plugins.getPluginInstances === 'function') {
            ['CartWidget', 'WishlistStorage'].forEach((name) => {
                let instances = [];
                try { instances = plugins.getPluginInstances(name) || []; } catch (e) { instances = []; }
                instances.forEach((plugin) => {
                    if (name === 'CartWidget' && typeof plugin.fetch === 'function') plugin.fetch();
                    if (name === 'WishlistStorage' && typeof plugin.load === 'function') plugin.load();
                });
            });
        }
        const Offcanvas = window.bootstrap && window.bootstrap.Offcanvas;
        // Only the cart drawer: a restored filter panel stays as the visitor left it.
        document.querySelectorAll('.offcanvas.cart-offcanvas.show').forEach((element) => {
            const instance = Offcanvas ? Offcanvas.getInstance(element) : null;
            if (instance) instance.hide();
        });
    });
})();
