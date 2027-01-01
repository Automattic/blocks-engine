import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
// On a phone the small print goes under the two links. Its tag stays inside the paragraph, and its rule with it.
const css='body{margin:0;font:14px/20px Arial}footer{display:flex;justify-content:space-between;gap:20px}footer a{text-decoration:none}@media(max-width:600px){footer{flex-wrap:wrap}footer small{order:3;width:100%}}';
const page=item=>`<style>${css.replace('footer small',`footer ${item}`)}</style><main><h1>Page</h1></main><footer><a href="/">Cafe</a><${item}>Sample plans and location</${item}><a href="#top">Back to top</a></footer>`;
const browser=await chromium.launch();
try{for(const item of ['small','span']){
 const source=page(item);
 const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';$html=json_decode($argv[1]);echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform($html)->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
 const styles=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
 const open=async(html,width)=>{const page=await browser.newPage({viewport:{width,height:600}});await page.setContent(html);return page;};
 const places=async(html,width)=>(await open(html,width)).locator('footer').evaluate(footer=>{const top=footer.getBoundingClientRect().top,walker=document.createTreeWalker(footer,NodeFilter.SHOW_TEXT),found={};while(walker.nextNode()){const text=walker.currentNode.data.trim();if(!text)continue;const range=document.createRange();range.selectNodeContents(walker.currentNode);const box=range.getBoundingClientRect();found[text]=[box.left,box.top-top].map(Math.round);}return found;});
 const native=`<style>${styles}</style>${result.serialized_blocks}`;
 for(const width of [1000,390]) assert.deepEqual(await places(native,width),await places(source,width),`${item} at ${width}px`);
 // A paragraph without a box cannot take focus, so in the editor it has one.
 const editor=await open(`<style>${styles}</style><div class="editor-styles-wrapper">${result.serialized_blocks.replaceAll('<p class="','<p contenteditable="true" class="')}</div>`,1000);
 await editor.getByText('Sample plans').click();
 assert.equal(await editor.evaluate(()=>document.activeElement.tagName),'P','a click on the text edits it');
 }
 console.log('Kept tag item passed');
}finally{await browser.close();}
