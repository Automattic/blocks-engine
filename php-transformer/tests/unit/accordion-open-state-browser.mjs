import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import assert from 'node:assert/strict';
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright');
const directory=fileURLToPath(new URL('../..',import.meta.url));
const row=(name,open='')=>`<details class="item"${open}><summary class="title"><span>${name}?</span><span class="icon"><i class="plus">+</i><i class="minus">-</i></span></summary><div class="con"><p>${name} <span class="note">note</span></p></div></details>`;
const css='.item:not([open]) .note{display:none}.item{padding:10px}.item[open]{padding-bottom:30px}.item:not([open]) .con{display:none}.item[open]>.title{color:rgb(255,0,0)}.item[open]>.title .icon .plus{display:none}.item:not([open])>.title .icon .minus{display:none}.item[open] .con{padding:4px}.con{display:flex}';
const source=`<style>${css}</style><main><div class="faq">${row('One',' open')}${row('Two')}${row('Three')}</div><p>Intro</p><section>${row('Lone')}</section></main>`;
const result=JSON.parse(execFileSync('php',['-r',`require 'vendor/autoload.php';echo json_encode((new \\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\HtmlTransformer())->transform(json_decode($argv[1]))->toArray(),JSON_THROW_ON_ERROR);`,JSON.stringify(source)],{cwd:directory,encoding:'utf8',maxBuffer:16*1024*1024}));
const output=(result.assets||[]).filter(a=>a.kind==='css').map(a=>a.content).join('\n');
// What core/accordion's view script binds: `is-open` on the item,
// `aria-expanded` on the toggle and the panel's visibility.
const core=`.wp-block-accordion-heading__toggle{color:inherit;background:none;border:0;font:inherit}`;
const runtime=`const sync=(item,open)=>{item.classList.toggle('is-open',open);item.querySelector('.wp-block-accordion-heading__toggle').setAttribute('aria-expanded',String(open));item.querySelector('.wp-block-accordion-panel').hidden=!open;};
for(const item of document.querySelectorAll('.wp-block-accordion-item')){sync(item,item.classList.contains('is-open'));item.querySelector('button').addEventListener('click',()=>sync(item,!item.classList.contains('is-open')));}`;
const browser=await chromium.launch();
try{
 const page=await browser.newPage({viewport:{width:800,height:900}});
 await page.setContent(`<style>${core}</style><style>${output}</style>${result.serialized_blocks}<script>${runtime}</script>`);
 const read=(root,toggle)=>page.locator(root).evaluateAll((items,selector)=>items.map(item=>({
  panel:item.querySelector('.con').getClientRects().length>0,
  note:item.querySelector('.note').getClientRects().length>0,
  plus:item.querySelector('.plus').getClientRects().length>0,
  minus:item.querySelector('.minus').getClientRects().length>0,
  red:getComputedStyle(item.querySelector(selector)).color==='rgb(255, 0, 0)',
  bottom:getComputedStyle(item).paddingBottom,
 })),toggle);
 const open={panel:true,note:true,plus:false,minus:true,red:true,bottom:'30px'},closed={panel:false,note:false,plus:true,minus:false,red:false,bottom:'10px'};
 const rows=()=>read('.wp-block-accordion-item','.wp-block-accordion-heading__toggle');
 assert.deepEqual(await rows(),[open,closed,closed],'the captured state paints on load');
 await page.locator('.wp-block-accordion-heading__toggle').nth(1).click();
 assert.deepEqual(await rows(),[open,open,closed],'a clicked row shows its panel and its open paint');
 await page.locator('.wp-block-accordion-heading__toggle').nth(0).click();
 assert.deepEqual(await rows(),[closed,open,closed],'a row open at capture closes completely');
 const panel=page.locator('details .con');
 assert.equal(await panel.isVisible(),false);
 await page.locator('details summary').click();
 assert.equal(await panel.isVisible(),true,'a lone core/details keeps its own open attribute');
 console.log('Accordion rows follow the source open state after clicks');
}finally{await browser.close();}
