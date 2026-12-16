const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('shopware/custom/plugins/HollywoolPerf/src/Resources/app/storefront/src/main.js','utf8');
function element(attrs={}) { return {attrs:{...attrs},classList:{add(){},remove(){},contains(){return true}},addEventListener(){},getAttribute(k){return this.attrs[k]??null},setAttribute(k,v){this.attrs[k]=v},removeAttribute(k){delete this.attrs[k]},hasAttribute(k){return Object.hasOwn(this.attrs,k)}}; }
function run(marked, activePrimary=true) {
 const preview=element({src:'original.jpg',srcset:'160.jpg 160w, 280.jpg 280w',...(marked?{'data-hw-swatch-srcset':'true'}:{})});
 const main=element({src:'old.jpg',srcset:'old-small.jpg', 'data-srcset':'old-small.jpg'}), thumb=element(),zoom=element();
 const label={title:'Exact colour',querySelector(){return preview}};
 const document={querySelector(s){if(s.includes('single-image'))return null;if(s.includes('tns-slide-active') && s.includes('primaryImageOfPage'))return activePrimary ? main : null;if(s.includes('thumbnails'))return thumb;if(s.includes('zoom-modal'))return zoom;return null}};
 const sandbox={document};vm.createContext(sandbox);vm.runInContext(source.slice(source.indexOf('        function previewVariantImage('),source.indexOf('        function getVariantPreviewLabel(')),sandbox);
 sandbox.previewVariantImage({labels:[label]});return [main,thumb,zoom];
}
test('optimistic gallery, thumbnail and zoom keep original quality before AJAX returns',()=>{for(const image of run(true)){assert.equal(image.attrs.src,'original.jpg');assert.equal(image.attrs['data-src'],'original.jpg');assert.equal(image.attrs['data-full-image'],'original.jpg');assert.equal(image.attrs.srcset,undefined);assert.equal(image.attrs['data-srcset'],undefined)}});
test('native full-resolution srcset remains supported for unmarked swatches',()=>{for(const image of run(false)){assert.equal(image.attrs.src,'original.jpg');assert.equal(image.attrs.srcset,'160.jpg 160w, 280.jpg 280w');assert.equal(image.attrs['data-srcset'],image.attrs.srcset)}});

test('an inactive cover is left alone while a different gallery slide is active',()=>{assert.equal(run(true,false)[0].attrs.src,'old.jpg')});

function sourceImage() {
 const attrs={},listeners=new Map(),writes=[];
 return {attrs,writes,listeners,
  addEventListener(k,f){listeners.set(k,f)},removeEventListener(k,f){if(listeners.get(k)===f)listeners.delete(k)},
  setAttribute(k,v){attrs[k]=v},removeAttribute(k){delete attrs[k]},
  set src(v){writes.push(v);attrs.src=v},get src(){return attrs.src},
  set srcset(v){assert.ok(listeners.has('error'),'fallback registered before responsive source');attrs.srcset=v},
  set sizes(v){attrs.sizes=v},error(){listeners.get('error')?.()}
 };
}
function setSources(image,item) {
 const sandbox={};vm.createContext(sandbox);
 vm.runInContext(source.slice(source.indexOf('        function setSwatchImageSources('),source.indexOf('        function hydrateLargeVisualConfiguratorMedia(')),sandbox);
 sandbox.setSwatchImageSources(image,item);
}
for (const site of ['hydrateLargeVisualConfiguratorMedia','createProductCardSwatchButton']) {
 test(site+': uses the shared one-shot source setup',()=>{
  const start=source.indexOf('        function '+site+'(');
  const end=source.indexOf('        function ',start+20);
  assert.match(source.slice(start,end),/setSwatchImageSources\(image, item\)/);
 });
 test(site+': thumbnail404 falls back to exact original; original404 cannot loop',()=>{
  const image=sourceImage();setSources(image,{image:'https://example.test/media/exact.jpg',swatchSrcset:'https://example.test/thumbnail/exact_160.jpg 160w'});
  assert.equal(image.attrs['data-hw-swatch-srcset'],'true');
  image.attrs['data-srcset']='stale';image.error();
  assert.deepEqual(image.writes,['https://example.test/media/exact.jpg','https://example.test/media/exact.jpg']);
  for(const key of ['srcset','sizes','data-srcset','data-hw-swatch-srcset'])assert.equal(image.attrs[key],undefined);
  assert.equal(image.listeners.size,0);image.error();image.error();assert.equal(image.writes.length,2);
 });
}
test('missing thumbnail uses original directly without error retry',()=>{
 const image=sourceImage();setSources(image,{image:'exact.jpg',swatchSrcset:''});image.error();assert.deepEqual(image.writes,['exact.jpg']);assert.equal(image.listeners.size,0);
});
test('hydration never inserts an arbitrary image for an ambiguous combination',()=>{
 const guard=source.match(/if \((item\.image .*?)\) \{\s*label\.textContent = '';/);
 assert.ok(guard);
 for (const ambiguous of [true,false]) {
  const label={hasAttribute:key=>ambiguous && key==='data-hw-ambiguous-preview',querySelector:()=>null};
  assert.equal(vm.runInNewContext(guard[1],{item:{image:'candidate.jpg'},label}),!ambiguous);
 }
});
