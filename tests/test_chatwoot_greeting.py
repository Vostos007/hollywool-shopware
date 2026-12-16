"""Run the shipped invitation script with a browser boundary stub; no network or customers."""
import re
import ast
import json
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
VIEWS = ROOT / 'shopware/custom/plugins/HollywoolChat/src/Resources/views/storefront'
LANGUAGE_LINE = "var language = '{{ locale|e('js') }}';"


def test_invitation():
    template = (VIEWS / 'component/chatwoot-greeting.html.twig').read_text()
    script = re.search(r'<script[^>]*>(.*?)</script>', template, re.S).group(1)
    catalog = json.loads((VIEWS.parents[1] / 'snippet/storefront.en-GB.json').read_text())
    messages = catalog['hollywool']['chatwoot']['invitation']
    codes = ast.literal_eval(re.search(r'for code in (\[.*?\])', template).group(1))
    assert set(codes) == set(messages) == set('bg hr cs da nl en et fi fr de el hu ga it lv lt mt pl pt ro sk sl es sv ru'.split())
    assert len(codes) == 25
    for field in ['message', 'close', 'cta']:
        assert "'hollywool.chatwoot.invitation.' ~ code ~ '." + field + "')|trans|striptags|e('js')" in template
    # Язык приглашения приходит локалью страницы (клэмп en/de/ru/fr в base),
    # а не опросом navigator: ру-браузер на en-витрине видит английский текст.
    assert LANGUAGE_LINE in script
    assert 'navigator' not in script
    base = (VIEWS / 'base.html.twig').read_text()
    assert "if app.request.attributes.get('_route') == 'frontend.home.page'" in base
    assert "chatwoot-greeting.html.twig' with {" in base
    assert 'locale: chatwootWidgetLocale' in base
    # Render only the translation and locale boundaries; execute the shipped behavior below.
    data = {code: [messages[code]['message'], messages[code]['close'], messages[code]['cta']] for code in codes}
    script = re.sub(r'var greetings = \{.*?\n    \};', lambda _: 'var greetings = ' + json.dumps(data) + ';', script, count=1, flags=re.S)
    script = script.replace(LANGUAGE_LINE, 'var language = __HW_PAGE_LOCALE__;')
    result = subprocess.run(['node', '-e', r'''
const vm = require('node:vm');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const source = fs.readFileSync(0, 'utf8');
function run(pageLocale, options = {}) {
  const events = {}, documentEvents = {}, elements = [], timers = [], calls = [];
  let now = 2000;
  const storage = options.storage || new Map();
  function element() { return {children: [], events: {}, attrs: {}, style: {},
    addEventListener(name, fn) {this.events[name] = fn;},
    setAttribute(name, value) {this.attrs[name] = value;},
    append(...items) {this.children.push(...items);},
    remove() {this.removed = true;}
  }; }
  const context = {
    // Стаб браузера заведомо чужим языком: если скрипт снова полезет в navigator,
    // выбор уйдёт мимо страницы и ассерты ниже это поймают.
    navigator: {languages: options.navigatorLanguages || ['xx-XX'], language: 'xx'},
    performance: {now: () => now},
    sessionStorage: {
      getItem: key => {if (options.blocked) throw Error('blocked'); return storage.get(key);},
      setItem: (key, value) => {if (options.blocked) throw Error('blocked'); storage.set(key, value);}
    },
    document: {hidden: !!options.hidden, createElement: element,
      addEventListener: (name, fn) => documentEvents[name] = fn,
      querySelector: () => options.offer ? {getBoundingClientRect:()=>({height:options.offerHeight ?? 150})} : null,
      querySelectorAll: () => (options.panels || []).map(rect => ({getBoundingClientRect:()=>rect})),
      body: {appendChild: el => elements.push(el)}},
    window: {innerWidth: options.mobile ? 390 : 1280, innerHeight:844, $chatwoot: {toggle: state => calls.push(state)},
      addEventListener: (name, fn) => events[name] = fn},
    setTimeout: (fn, delay) => timers.push({fn, delay, due:now+delay})
  };
  // Локаль страницы подставляется на каждый прогон так, как её рендерит twig.
  vm.runInNewContext(source.split('__HW_PAGE_LOCALE__').join(JSON.stringify(pageLocale)), context);
  assert.equal(elements.length, 0);
  events['chatwoot:ready']();
  assert.equal(timers[0].delay, 33000);
  if (options.opened) events['chatwoot:opened']();
  function advance(to) {
    while (timers.length && timers[0].due <= to) {
      const timer = timers.shift(); now = timer.due; timer.fn();
    }
    now = to;
  }
  if (!options.defer) advance(35000);
  return {elements, events, calls, storage, advance, documentEvents};
}

const waiting = run('en', {defer:true});
waiting.advance(34999); assert.equal(waiting.elements.length,0);
waiting.advance(35000); assert.equal(waiting.elements.length,1);
for (const event of ['click','keydown']) {
  const r=run('en',{defer:true});
  r.advance(34000); r.documentEvents[event]();
  r.advance(35000); assert.equal(r.elements.length,0,event);
  r.advance(43999); assert.equal(r.elements.length,0,event);
  r.advance(44000); assert.equal(r.elements.length,1,event);
}
const offerOptions={offer:true,defer:true};
const offer=run('ru',offerOptions);
offer.advance(45000); assert.equal(offer.elements.length,0);
assert.equal(offer.storage.size,0);
offerOptions.offer=false;
offer.advance(54999); assert.equal(offer.elements.length,0);
offer.advance(55000); assert.equal(offer.elements.length,1);
assert.equal(run('en',{offer:true,offerHeight:0}).elements.length,1);
const repeated=run('en',{defer:true});
repeated.advance(34000);repeated.documentEvents.click();
repeated.advance(43000);repeated.documentEvents.click();
repeated.advance(52999);assert.equal(repeated.elements.length,0);
repeated.advance(53000);assert.equal(repeated.elements.length,1);

const languages = 'bg hr cs da nl en et fi fr de el hu ga it lv lt mt pl pt ro sk sl es sv ru'.split(' ');
const seen = new Set();
for (const lang of languages) {
  const r = run(lang);
  assert.equal(r.elements.length, 1, lang);
  const card = r.elements[0];
  assert.equal(card.lang, lang);
  assert.ok(card.children[0].children[0].textContent.length > 20);
  assert.ok(card.children[0].children[1].textContent.length > 2);
  assert.ok(card.children[1].attrs['aria-label']);
  seen.add(card.children[0].children[0].textContent);
  assert.equal(r.calls.length, 0);
  card.children[1].events.click();
  assert.ok(card.removed);
  assert.equal(run(lang, {storage:r.storage}).elements.length, 0);
}
assert.equal(seen.size, 25);
// D1: локаль страницы главнее браузера — любые navigator-наборы её не меняют.
for (const stub of [['ru','en'], ['ja-JP','fr-FR','de-DE'], [], ['pt-PT'], ['en-US']]) {
  assert.equal(run('en', {navigatorLanguages: stub}).elements[0].lang, 'en');
  assert.equal(run('de', {navigatorLanguages: stub}).elements[0].lang, 'de');
}
for (const options of [{blocked:true},{hidden:true},{opened:true}])
  assert.equal(run('en', options).elements.length, 0);
const mobile = run('ru', {mobile:true,panels:[{top:661,height:183},{top:630,height:214}]});
assert.equal(mobile.elements[0].style.bottom, '226px');
const open = run('de');
open.elements[0].children[0].children[1].events.click();
assert.deepEqual(open.calls, ['open']);
assert.ok(open.elements[0].removed);
const escape = run('en');
escape.elements[0].events.keydown({key:'Escape'});
assert.ok(escape.elements[0].removed);
const message = run('en');
message.events['chatwoot:on-message']();
assert.ok(message.elements[0].removed);
console.log('PASS:page locale beats navigator,25 snippet locales,35s/quiet10s/language-offer exclusion, dismiss/revisit, open, hidden/storage failure');
'''], input=script, text=True, capture_output=True)
    assert result.returncode == 0, result.stdout + result.stderr
    print(result.stdout.strip())


if __name__ == '__main__':
    test_invitation()
