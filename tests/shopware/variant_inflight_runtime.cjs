const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js', 'utf8');
function harness() {
  const calls = [];
  const sandbox = {AbortController, Error, Promise, URL, WeakMap, fetch(url, options) {
    return new Promise((resolve, reject) => {
      calls.push({url, options, resolve, reject});
      options.signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), {name:'AbortError'})), {once:true});
    });
  }};
  vm.createContext(sandbox);
  const start = source.indexOf('        // HW_VARIANT_INFLIGHT_START');
  const end = source.indexOf('        // HW_VARIANT_INFLIGHT_END');
  assert.ok(start >= 0 && end > start, 'in-flight request owner exists');
  vm.runInContext(source.slice(start,end), sandbox);
  const keyStart = source.indexOf('        function configuratorCombinationKey(');
  const keyEnd = source.indexOf('        function selectedConfiguratorOptionIds(', keyStart);
  vm.runInContext(source.slice(keyStart, keyEnd), sandbox);
  return {sandbox, calls};
}
const tick = () => new Promise(resolve => setImmediate(resolve));
const answer = (call, value, json=true) => call.resolve({ok:true,json:()=>Promise.resolve(value),text:()=>Promise.resolve(value)});
test('matching in-flight hover is claimed once with no duplicate request', async () => {
  const {sandbox:s,calls} = harness(), form={};
  const entry=s.startVariantPrefetch(form,'/switch?A');
  const owner=new AbortController();
  assert.equal(s.claimVariantRequest(form,'/switch?A',owner),entry);
  assert.equal(calls.length,1);
  answer(calls[0],{url:'/child-a'}); await tick();
  assert.equal(calls.length,2); answer(calls[1],'<child-a>');
  assert.equal(await entry.promise,'<child-a>');
  assert.equal(entry.url,'/child-a');
});
test('settled bodies are discarded, not reused as a price/stock cache', async () => {
  const {sandbox:s,calls}=harness(), form={};
  const entry=s.startVariantPrefetch(form,'/switch?A');
  answer(calls[0],{url:'/a'}); await tick(); answer(calls[1],'a'); await entry.promise; await tick();
  const next=s.claimVariantRequest(form,'/switch?A',new AbortController());
  assert.notEqual(next,entry); assert.equal(calls.length,3);
  next.controller.abort(); await assert.rejects(next.promise);
});
test('changed combination aborts old prefetch and requests exact new one', async () => {
  const {sandbox:s,calls}=harness(), form={};
  const old=s.startVariantPrefetch(form,'/switch?A');
  const next=s.claimVariantRequest(form,'/switch?B',new AbortController());
  assert.equal(old.controller.signal.aborted,true); assert.notEqual(next,old);
  assert.equal(calls[1].url,'/switch?B'); next.controller.abort(); await assert.rejects(next.promise);
});
test('new switch abort propagates to a claimed prefetch', async () => {
  const {sandbox:s}=harness(), form={};
  const entry=s.startVariantPrefetch(form,'/switch?A'), owner=new AbortController();
  s.claimVariantRequest(form,'/switch?A',owner); owner.abort();
  assert.equal(entry.controller.signal.aborted,true); await assert.rejects(entry.promise);
});
test('aborted entry cannot be claimed', async () => {
  const {sandbox:s,calls}=harness(), form={};
  const old=s.startVariantPrefetch(form,'/switch?A'); old.controller.abort();
  const next=s.claimVariantRequest(form,'/switch?A',new AbortController());
  assert.notEqual(old,next); assert.equal(calls.length,2); next.controller.abort(); await assert.rejects(next.promise);
});
test('HTTP and missing URL errors are never treated as variant markup', async () => {
  for (const stage of ['resolve','missing','html']) {
    const {sandbox:s,calls}=harness(), entry=s.claimVariantRequest({},'/switch?A',new AbortController());
    if(stage==='resolve') calls[0].resolve({ok:false,status:500});
    else {answer(calls[0],stage==='missing'?{}:{url:'/a'}); if(stage==='html'){await tick();calls[1].resolve({ok:false,status:503});}}
    await assert.rejects(entry.promise);
  }
});
test('older completion cannot delete a newer prefetch', async () => {
  const {sandbox:s}=harness(), form={};
  const old=s.startVariantPrefetch(form,'/switch?A');
  const next=s.startVariantPrefetch(form,'/switch?B'); await tick();
  assert.equal(s.claimVariantRequest(form,'/switch?B',new AbortController()),next);
  next.controller.abort(); await assert.rejects(next.promise);
});
test('URL and head commit before gallery await, commerce guards remain', () => {
  const body=source.slice(source.indexOf('function runAjaxVariantSwitch('),source.indexOf('// Pointer-adjacent variant prefetch'));
  assert.ok(body.indexOf('window.history.replaceState') < body.indexOf('await syncImageAttributes'));
  assert.match(body,/claimVariantRequest\(form, switchUrl, abortController, target\)/);
  assert.match(body,/buyFormSynced = syncBuyForm\(sourceDocument\) === true/);
  assert.match(body,/delete form.dataset.hollywoolSwitchQueuedSubmit/);
  assert.match(body,/pendingVariantRequests.get\(form\) !== abortController/);
});

function switchHarness() {
  const {sandbox:s,calls}=harness(), log=[], galleries=[];
  s.pendingVariantRequests=new WeakMap();
  s.URLSearchParams=URLSearchParams;
  s.v109PaletteActivation=null;
  s.collectVariantOptions=form=>form.options || {colour:s.colour};
  s.setVariantBuyPending=value=>log.push(['pending',value]);
  s.previewVariantSelection=()=>{};
  s.DOMParser=class {parseFromString(markup){return s.pages?.[markup] || {title:markup};}};
  for(const name of ['syncTextContent','replaceElement','capturePdpSectionOpenState','syncPdpKeyFacts','restorePdpSectionOpenState','reconcileVariantPreview','replaceHeadElement','updateMobileColourPickerSummary','restoreMobileColourPickerState','maybeScrollMediaIntoView','syncRestockBlocks']) s[name]=()=>{};
  s.syncBuyForm=doc=>{log.push(['buy',doc.title]);return true};
  s.syncImageAttributes=()=>new Promise(resolve=>galleries.push(resolve));
  s.apply=()=>log.push(['apply',s.document.title]);
  s.CustomEvent=class {};
  s.document={querySelector:()=>null,dispatchEvent:()=>{}};
  s.window={history:{state:null,replaceState:(state,title,url)=>log.push(['url',url])},location:{assign:url=>log.push(['navigate',url])}};
  vm.runInContext(source.slice(source.indexOf('        function runAjaxVariantSwitch('),source.indexOf('        // Pointer-adjacent variant prefetch')),s);
  const form={dataset:{},getAttribute:()=>JSON.stringify({url:'/switch'}),closest:()=>null,querySelector:()=>null,dispatchEvent() {}};
  return {s,calls,log,galleries,form};
}

test('superseded gallery completion cannot commit old route or final UI work', async () => {
  const {s,calls,log,galleries,form}=switchHarness();
  s.colour='a'; s.runAjaxVariantSwitch(form,{name:'colour'},{open:false});
  answer(calls[0],{url:'/a'});await tick();answer(calls[1],'a');await tick();
  assert.deepEqual(log.filter(e=>e[0]==='url'),[['url','/a']]);
  assert.equal(galleries.length,1);
  s.colour='b';s.runAjaxVariantSwitch(form,{name:'colour'},{open:false});
  galleries[0]();await tick();
  assert.equal(log.filter(e=>e[0]==='apply').length,0);
  assert.equal(form.dataset.hollywoolSwitchPending,'1');
  answer(calls[2],{url:'/b'});await tick();answer(calls[3],'b');await tick();galleries[1]();await tick();
  assert.deepEqual(log.filter(e=>e[0]==='url'),[['url','/a'],['url','/b']]);
  assert.deepEqual(log.filter(e=>e[0]==='apply'),[['apply','b']]);
  assert.equal(log.filter(e=>e[0]==='navigate').length,0);
  assert.equal(form.dataset.hollywoolSwitchPending,undefined);
});

test('claim during HTML transfer is aborted on superseding selection', async () => {
  const {sandbox:s,calls}=harness(), form={};
  const entry=s.startVariantPrefetch(form,'/switch?A');
  answer(calls[0],{url:'/a'});await tick();
  const owner=new AbortController();
  assert.equal(s.claimVariantRequest(form,'/switch?A',owner),entry);
  assert.equal(calls.length,2);owner.abort();
  assert.equal(calls[1].options.signal.aborted,true);
  await assert.rejects(entry.promise);
});


test('hover and click build the native request from the complete same selection', () => {
  const {sandbox:s} = harness();
  s.URLSearchParams = URLSearchParams;
  const field = {name:'colour'};
  const options = {colour:'black red',size:'small'};
  const form = value => ({getAttribute:() => value});
  const url = s.variantSwitchUrl(form('{"url":"/fr/detail/switch"}'), field, options);
  const target = new URL(url,'https://example.test');
  assert.equal(target.pathname,'/fr/detail/switch');
  assert.equal(target.searchParams.get('switched'),'colour');
  assert.deepEqual(JSON.parse(target.searchParams.get('options')),options);
  assert.equal(s.variantSwitchUrl(form(null),field,options),null);
  assert.equal(s.variantSwitchUrl(form('invalid'),field,options),null);
});

test('exact target requires the complete current option combination and a storefront URL', () => {
  const {sandbox:s} = harness();
  s.window = {location:{href:'https://example.test/fr/yarn', origin:'https://example.test'}};
  const attrs = {
    'data-hw-variant-preview-combination-key':'blue|small',
    'data-hw-variant-id':'blue-small',
    'data-hw-variant-detail-url':'/fr/yarn-blue-small',
  };
  const label = {classList:{contains:() => true}, getAttribute:key => attrs[key]};
  const field = {labels:[label]};
  assert.equal(s.exactVariantTarget(field,{size:'small',colour:'blue'}).url, 'https://example.test/fr/yarn-blue-small');
  assert.equal(s.exactVariantTarget(field,{size:'large',colour:'blue'}), null);
  assert.equal(s.exactVariantTarget(field,{colour:'blue'}), null);
  attrs['data-hw-variant-detail-url'] = '//other.example/yarn';
  assert.equal(s.exactVariantTarget(field,{size:'small',colour:'blue'}), null);
  attrs['data-hw-variant-detail-url'] = 'http://[';
  assert.equal(s.exactVariantTarget(field,{size:'small',colour:'blue'}), null);
});

test('one exact GET is shared with the click and an HTTP failure restores native resolution', async () => {
  const {sandbox:s,calls} = harness(), form = {};
  const target = {id:'blue-small',url:'/fr/yarn-blue-small'};
  const warming = s.startVariantPrefetch(form, '/switch?blue-small', target);
  const entry = s.claimVariantRequest(form, '/switch?blue-small', new AbortController(), target);
  assert.equal(entry, warming);
  assert.deepEqual(calls.map(call => call.url), ['/fr/yarn-blue-small']);
  assert.equal(calls[0].options.redirect, 'error');
  calls[0].resolve({ok:false,status:404});
  await tick();
  assert.equal(entry.exactTarget, null);
  assert.deepEqual(calls.map(call => call.url), ['/fr/yarn-blue-small', '/switch?blue-small']);
  answer(calls[1], {url:'/fr/yarn-fallback'});
  await tick();
  answer(calls[2], 'native markup');
  assert.equal(await entry.promise, 'native markup');
  assert.equal(entry.url, '/fr/yarn-fallback');
});

test('exact response requires both the selected option groups and native buy id', () => {
  const {sandbox:s} = harness();
  const expected = {colour:'blue',size:'small'};
  const target = {id:'blue-small',url:'/fr/yarn-blue-small'};
  const nativeForm = {};
  function doc(id) {
    return {querySelector(selector) {
      return selector === 'form[data-variant-switch]' ? nativeForm : id && {value:id};
    }};
  }
  s.collectVariantOptions = () => ({colour:'blue',size:'small'});
  assert.equal(s.variantDocumentMatches(doc('blue-small'), expected, target), true);
  assert.equal(s.variantDocumentMatches(doc('black-small'), expected, target), false);
  assert.equal(s.variantDocumentMatches(doc(null), expected, target), false);
  s.collectVariantOptions = () => ({colour:'blue',size:'large'});
  assert.equal(s.variantDocumentMatches(doc('blue-small'), expected, target), false);
});


test('stale HTTP 200 on the exact URL cannot touch checkout data before native recovery', async () => {
  const {s,calls,log,galleries,form} = switchHarness();
  s.exactVariantTarget = () => ({id:'child-a',url:'/exact-child-a'});
  s.pages = {
    stale: {title:'stale',querySelector(selector) {
      return selector === 'form[data-variant-switch]' ? {options:{colour:'a'}} : {value:'wrong-child'};
    }},
    native: {title:'native'},
  };
  s.colour = 'a';
  s.runAjaxVariantSwitch(form,{name:'colour'},{open:false});
  assert.equal(calls[0].url, '/exact-child-a');
  answer(calls[0], 'stale');
  await tick();
  assert.match(calls[1].url, /^\/switch\?/);
  assert.deepEqual(log, [['pending',true]]);
  answer(calls[1], {url:'/native-child-a'});
  await tick();
  answer(calls[2], 'native');
  await tick();
  assert.deepEqual(log.filter(event=>['buy','url'].includes(event[0])), [['buy','native'],['url','/native-child-a']]);
  galleries[0]();
  await tick();
  assert.equal(form.dataset.hollywoolSwitchPending, undefined);
});
