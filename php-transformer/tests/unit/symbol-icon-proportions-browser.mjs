import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// A round button takes its height from its width. The arrow from the page's symbols fills half of it.
const css='body{margin:0}.controls{display:flex;align-items:center}.round{width:50px;aspect-ratio:1;display:grid;place-items:center;padding:0;border:1px solid;border-radius:50%;background:none}.round .arr{width:50%;height:50%}';
const source=`<style>${css}</style><svg hidden><symbol id="arrow" viewBox="0 0 28 28"><path d="M2 14h23m-9-9 9 9-9 9" fill="none" stroke="#000"/></symbol></svg><main><h1>Show</h1><div class="controls"><button class="round" aria-label="Next"><svg class="arr"><use href="#arrow"/></svg></button></div></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const icons=(result.assets||[]).filter(a=>a.source==='inline-svg');
const browser=await chromium.launch();
try{
 const box=async html=>{const page=await browser.newPage();await page.route('http://site.test/**',route=>{const icon=icons.find(a=>route.request().url().endsWith(a.path));return icon?route.fulfill({contentType:'image/svg+xml',body:icon.content}):route.fulfill({contentType:'text/html',body:html});});await page.goto('http://site.test/');return page.locator('.controls button').evaluate(b=>[b,b.querySelector('.arr')].map(e=>{const r=e.getBoundingClientRect();return [Math.round(r.width),Math.round(r.height)];}));};
 const native=await box(`<style>.wp-block-button__link{box-sizing:border-box;cursor:pointer}</style><style>${styles}</style>${result.serialized_blocks}`);
 assert.deepEqual(native,await box(source));
 console.log('Symbol icon proportions passed');
}finally{await browser.close();}
