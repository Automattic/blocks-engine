import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// A label stands on a stem. One rule places it by the stem's length, another shortens the stem on a phone.
const css='body{margin:0}.picture{position:relative;height:200px}.label{position:absolute;transform:translate(-50%,calc(-100% - var(--stem)));margin:0;border:0;padding:8px;background:#fff;font:16px/20px Arial}@media(max-width:600px){.picture .label{--stem:14px!important}}';
const source=`<style>${css}</style><main><h1>Market</h1><div class="picture"><button type="button" class="label" style="left:40%;top:60%;--stem:26px">la naranja</button></div></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
assert.ok(result.serialized_blocks.includes('wp:button '),'the label becomes a button block');
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const bottom=async(html,width)=>{const page=await browser.newPage({viewport:{width,height:600}});await page.setContent(html);return page.getByText('la naranja',{exact:true}).evaluate(label=>Math.round(label.getBoundingClientRect().bottom-label.closest('.picture').getBoundingClientRect().top));};
 for(const width of [1000,390]) assert.equal(await bottom(`<style>${styles}</style>${result.serialized_blocks}`,width),await bottom(source,width),`${width}px`);
 console.log('Button placement variable passed');
}finally{await browser.close();}
