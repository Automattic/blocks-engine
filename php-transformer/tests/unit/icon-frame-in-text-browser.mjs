import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// A rule that names `svg` draws a circle around an arrow in a line of text. The image the arrow becomes keeps it.
const css='*{margin:0;padding:0;box-sizing:border-box}.time{display:flex}.time svg{width:35px;height:35px;padding:6px;margin-left:9px;border:1px solid rgb(9,9,9);border-radius:50%;background:rgb(250,240,230)}@media(max-width:600px){.time svg{padding:3px;border-color:rgb(99,0,0)}}';
const source=`<style>${css}</style><main><p class="time">40 min <svg class="ne" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h17"/></svg></p></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const frame=async(html,icon,width)=>{const page=await browser.newPage({viewport:{width,height:600}});await page.setContent(html);return page.locator(icon).evaluate(e=>{const s=getComputedStyle(e);return [e.getBoundingClientRect().width,s.paddingTop,s.marginLeft,s.borderTopWidth,s.borderTopColor,s.borderTopLeftRadius,s.backgroundColor];});};
 for(const width of [1000,400]) assert.deepEqual(await frame(`<style>${styles}</style>${result.serialized_blocks}`,'.time img',width),await frame(source,'.time svg',width),`${width}px`);
 console.log('Icon frame in text passed');
}finally{await browser.close();}
