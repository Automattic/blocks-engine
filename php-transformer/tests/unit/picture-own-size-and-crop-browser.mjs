import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// A picture keeps the width its attribute gives it where no rule sizes it, and the crop its own style gives it.
const file='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 60 60" width="60" height="60"><path d="M0 0h60v60z"/></svg>';
const source=`<style>body{margin:0}img{display:block;max-width:100%}.photo{height:200px;overflow:hidden}.photo img{width:100%;height:100%;object-fit:cover}@media(max-width:600px){.story img{width:42px;height:42px}}.hero{position:relative;height:200px}.hero img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:50% 100%}</style><main><div class="story"><img src="flower.svg" width="58" height="58" alt="Flower"><h2>Our café</h2></div><div class="photo"><img src="lake.svg" width="2400" height="1500" alt="Lake" style="object-position:50% 20%"></div><section class="hero"><picture><source media="(max-width:600px)" srcset="boat-phone.svg"><img src="boat.svg" width="2400" height="1480" alt="Boat"></picture><h1>Steamboats</h1></section></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const pictures=async(html,width)=>{const page=await browser.newPage({viewport:{width,height:900}});await page.route('**/*',route=>route.fulfill(route.request().url().endsWith('.svg')?{contentType:'image/svg+xml',body:file}:{contentType:'text/html',body:html}));await page.goto('http://fixture.test/');return page.locator('img').evaluateAll(all=>all.map(e=>{const r=e.getBoundingClientRect();return [r.width,r.height,getComputedStyle(e).objectPosition];}));};
 const native=`<style>.wp-block-image{margin:0 0 1em}.wp-block-image img{height:auto;max-width:100%;vertical-align:bottom}</style><style>${styles}</style>${result.serialized_blocks.replace(/<img src="boat\.svg"[^>]*>/,'<picture><source media="(max-width:600px)" srcset="boat-phone.svg">$&</picture>')}`; // the theme puts the picture back
 for(const width of [1000,500]) assert.deepEqual(await pictures(native,width),await pictures(source,width),`${width}px`);
 console.log('Picture own size and crop passed');
}finally{await browser.close();}
