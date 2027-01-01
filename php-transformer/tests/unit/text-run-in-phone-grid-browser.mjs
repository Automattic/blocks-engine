import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// A price and the words after it are one line on a desktop, and two cells of a grid on a phone.
const css='body{margin:0;font:16px/20px Arial}.price h3,.price p{margin:0}.price strong{font-size:30px;line-height:30px}@media(max-width:760px){.price{display:grid;grid-template-columns:1fr 1fr;text-align:right}.price h3,.price .when{grid-column:1;text-align:left}.price strong{grid-row:1;grid-column:2}}@media(max-width:400px){.price{display:block}}';
const source=`<style>${css}</style><main><article class="price"><h3>Morning</h3><p class="when">8 am</p><strong>42</strong> per session</article></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const places=async(html,width)=>{const page=await browser.newPage({viewport:{width,height:800}});await page.setContent(html);return page.locator('.price').evaluate(card=>{const top=card.getBoundingClientRect().top,walker=document.createTreeWalker(card,NodeFilter.SHOW_TEXT),found={};while(walker.nextNode()){const text=walker.currentNode.data.trim();if(!text)continue;const range=document.createRange();range.selectNodeContents(walker.currentNode);const box=range.getBoundingClientRect();found[text]=[Math.round(box.right),Math.round(box.top-top)];}return found;});};
 for(const width of [1000,600,380]) assert.deepEqual(await places(`<style>${styles}</style>${result.serialized_blocks}`,width),await places(source,width),`${width}px`);
 console.log('Text run in a phone grid passed');
}finally{await browser.close();}
