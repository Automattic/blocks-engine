import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// The line between two numbers is shorter and thinner on a phone. The spacer it becomes saves its desktop size inline.
const css=':root{--thin:1px}body{margin:0;font:13px/20px Arial}.counter{display:flex;align-items:center;gap:16px}.track{width:112px;height:2px;background:#888}@media(max-width:600px){.track{width:68px;height:var(--thin)}}';
const source=`<style>${css}</style><main><h1>Show</h1><div class="counter"><span>01</span><span class="track"></span><span>03</span></div></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
assert.ok(result.serialized_blocks.includes('wp:spacer'),'the line becomes a spacer');
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const line=async(html,width)=>{const page=await browser.newPage({viewport:{width,height:600}});await page.setContent(html);return page.locator('.track').evaluate(e=>{const r=e.getBoundingClientRect();return [r.width,r.height];});};
 for(const width of [1000,390]) assert.deepEqual(await line(`<style>${styles}</style>${result.serialized_blocks}`,width),await line(source,width),`${width}px`);
 console.log('Decorative line phone size passed');
}finally{await browser.close();}
