import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// A drawing laid over a corner of a photo keeps the share of the photo's width its rule gives it.
const svg=name=>`<svg class="${name}" aria-hidden="true" viewBox="0 0 70 70"><path d="M5 5h60v60z"/></svg>`;
const source=`<style>body{margin:0}img,svg{display:block;max-width:100%}.portrait{position:relative;width:400px;height:300px}.portrait svg{position:absolute;top:0;right:2%;width:17%}.frame{position:relative;width:400px;height:300px}.sparks,.bolt{position:absolute}.bolt{top:10%;left:60%;width:9%}@media(max-width:600px){.bolt{width:20%}}.scene{position:relative;width:400px;height:300px}.scene>*:not(.photo),.bolt{position:absolute}.curl{width:22%;left:3%;top:5%}.bit{background:red;width:clamp(6px,1vw,10px);height:clamp(13px,2vw,23px);left:50%;top:10%}.flow{width:400px}.flow svg{width:25%}</style><main><div class="portrait"><img src="poppy.png" alt="Poppy">${svg('')}</div><div class="portrait"><img src="sam.png" alt="Sam">${svg('rays')}</div><div class="frame"><img src="ada.png" alt="Ada">${svg('bolt')}</div><div class="scene"><img class="photo" src="ada.png" alt="Ada"><img class="star" src="ada.png" alt="">${svg('curl')}<i class="bit"></i></div><div class="flow"><p>In the flow</p>${svg('')}</div></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const boxes=async(html,drawing,width)=>{const page=await browser.newPage({viewport:{width,height:1200}});await page.route('**/*',route=>route.fulfill(route.request().url().endsWith('.svg')?{contentType:'image/svg+xml',body:svg('').replace('<svg','<svg xmlns="http://www.w3.org/2000/svg"')}:route.request().url().endsWith('/')?{contentType:'text/html',body:html}:{status:404}));await page.goto('http://fixture.test/');return page.locator(drawing).evaluateAll(all=>all.map(e=>{const r=e.getBoundingClientRect(),h=e.closest('.portrait,.frame,.scene,.flow').getBoundingClientRect();return [r.left-h.left,r.width,r.height].map(Math.round);}));};
 const native=`<style>.wp-block-image{margin:0 0 1em}.wp-block-image img{height:auto;max-width:100%;vertical-align:bottom}</style><style>${styles}</style>${result.serialized_blocks}`;
 for(const width of [1000,500]) assert.deepEqual(await boxes(native,'figure img[src*="/inline-svg-"]',width),await boxes(source,'svg',width),`${width}px`);
 for(const width of [1000,500]) assert.deepEqual(await boxes(native,'.bit',width),await boxes(source,'.bit',width),`${width}px`);
 console.log('Placed drawing width passed');
}finally{await browser.close();}
