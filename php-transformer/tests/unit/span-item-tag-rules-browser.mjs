import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// On a phone the note goes under the two links. Its rule names the span, which has become a paragraph.
const css='body{margin:0;font:14px/20px Arial}footer{display:flex;justify-content:space-between;gap:20px}footer span{color:#626455}footer a{text-decoration:none}@media(max-width:600px){footer{flex-wrap:wrap}footer span{order:3;width:100%}}';
const source=`<style>${css}</style><main><h1>Page</h1></main><footer><a href="/">Dayroom</a><span>Sample plans and location</span><a href="#top">Back to top</a></footer>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
const browser=await chromium.launch();
try{
 const places=async(html,width)=>{const page=await browser.newPage({viewport:{width,height:600}});await page.setContent(html);return page.locator('footer').evaluate(footer=>{const top=footer.getBoundingClientRect().top,walker=document.createTreeWalker(footer,NodeFilter.SHOW_TEXT),found={};while(walker.nextNode()){const text=walker.currentNode.data.trim();if(!text)continue;const range=document.createRange();range.selectNodeContents(walker.currentNode);const box=range.getBoundingClientRect();found[text]=[box.left,box.top-top].map(Math.round);}return found;});};
 for(const width of [1000,390]) assert.deepEqual(await places(`<style>${styles}</style>${result.serialized_blocks}`,width),await places(source,width),`${width}px`);
 console.log('Span item tag rules passed');
}finally{await browser.close();}
