import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// Each link becomes a paragraph of its own. Its place among its siblings must stay the one the source gave it.
const row=n=>`<a class="row" href="#${n}"><time>${n} Jan</time><span>Open day ${n}<small>10 am</small></span></a>`;
const css=`.row{display:flex;gap:10px;border-top:1px solid #111}time{background:rgb(1,1,1)}
.dates a:nth-child(2) time{background:rgb(2,2,2)}.dates a:nth-of-type(3) time{background:rgb(3,3,3)}
.dates a:last-of-type{border-bottom:5px solid #111}.ends .row:last-child{border-bottom:7px solid #111}.ends .row:first-child{border-top-width:9px}.dates a:last-of-type:hover time{background:rgb(5,5,5)}.direct>a:nth-child(2) time{background:rgb(4,4,4)}`;
const source=`<style>${css}</style><main><div class="dates">${row(1)}${row(2)}${row(3)}<p>Choose a date</p></div><div class="ends"><h2>Ends</h2>${row(4)}${row(5)}</div><div class="ends">${row(6)}${row(7)}</div><div class="direct">${row(8)}${row(9)}</div></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
assert.equal(result.serialized_blocks.match(/<p class="[^"]*blocks-engine-synthetic-paragraph[^"]*"[^>]*><a class="row/g)?.length,9,'every link stands in a paragraph of its own');
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const look=async html=>{const page=await browser.newPage();await page.setContent(html);const rows=await page.locator('a.row').evaluateAll(rows=>rows.map(a=>[a.hash,getComputedStyle(a).borderTopWidth,getComputedStyle(a).borderBottomWidth,getComputedStyle(a.querySelector('time')).backgroundColor].join(' ')));
  for(const n of [2,3]){const time=page.locator(`a[href="#${n}"] time`);await time.hover();rows.push(await time.evaluate(e=>getComputedStyle(e).backgroundColor));}
  return rows;};
 assert.deepEqual(await look(`<style>${styles}</style>${result.serialized_blocks}`),await look(source));
 console.log('Loose link positions passed');
}finally{await browser.close();}
