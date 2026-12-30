const toggle = document.querySelector('.toggle')
const nav = document.querySelector('nav')
const searchBox = document.querySelector('dialog')
const field = searchBox.querySelector('input')
const entries = ["the tomatoes made it home harvest 23 august 2026 i took a basket down to the plot for the first time in weeks. up to now, i’ve eaten the evidence on the way home. i’ve been trying to photograph the first ripe tomato since the end of july. the trouble is that every time i find one, i give it a little tug to see if it’s ready, and then there it is, warm and slightly split, in the palm of my hand. it seems a shame to put it in my pocket. today, though, there were seventeen. i counted them twice because the yellow ones are quite good at hiding beneath the bottom leaves. one of the big red ones had grown round a bit of string and came away with a little waist. ##the kitchen scales i’d meant to weigh everything this year. there’s a neat column for it in the back of my notebook, next to the date and the variety. so far it contains one entry for nine radishes. today i got as far as putting the basket on the scales before remembering i had no idea what the basket weighed. by then the bread was in the toaster. i cut the biggest tomato across the middle, rubbed the toast with the cut end of a garlic clove and piled on the slices with salt and oil. i ate it standing at the counter, with my elbows over the sink. i’ve filled in the column anyway. two rounds of toast, a bowlful for tomorrow and three for next door.","a second chance for the peas growing 18 may 2026 the first row disappeared without a trace. for the second sowing, i borrowed a length of guttering. i put a little stick at each end of the first row of peas. for three weeks the sticks were the most impressive things in the bed. eventually i got down on my knees and went looking for a pea. i found a pale skin, a woodlouse and a surprising amount of old blue string. whatever had happened underground, there was very little point in watering it any more. ##a spare bit of gutter there was a short piece of guttering behind the shed next door. i asked if i could borrow it and came home with two pieces, a small bag of compost and a lengthy account of what the pigeons did last june. i stood the guttering on the back step, blocked the ends with little squares of cardboard and sowed the rest of the packet in two staggered lines. this time i could check for signs of life every time i went out to empty the teapot. yesterday i took the whole lot down to the plot. the first half slid beautifully into the shallow trench i’d dug. the other half fell out sideways onto my boot. i went back this morning to see how they’d fared. one small tendril had already wound itself twice round a twig. i’m going to take that as a good sign.","making room for a chair plot life 26 april 2026 a clear-out of the little green shed, a biscuit tin full of surprises and somewhere to sit when it rains. the shed door opens about a foot before it hits something solid. for the past month i’ve been turning sideways, breathing in and fishing out the fork by its handle. on saturday i finally emptied the place. the obstruction was a sack of sand. behind it were fourteen flowerpots nested so tightly together that i’ve decided to count them as one, two left gloves and a biscuit tin with a picture of a spaniel on the lid. i took the tin out into the sunshine to open it. inside were dozens of beautifully sharpened little pencils. i’d been keeping a pencil behind my ear all morning and had already lost it twice. ##the best seat on the plot once the tools were hanging up and the sand was tucked under the bench, there was just enough space by the window for the folding chair i’d brought from home. i’d always imagined i’d sit facing out of the open door. from the window, though, you can see right along the path to the gate, and the little strip of flowers the last gardener left behind is at eye level. it started raining at half past three. i made a cup of tea from the flask, found a dry page in my notebook and sat there for a good twenty minutes, drawing up a list of things to do when it stopped. i left a pencil on the windowsill.","a key for plot no. 7 plot life 14 march 2026 what i thought i’d do on the first saturday, and what i actually managed before lunch. the key came on a loop of green string with a little plastic label that said 7. i put it straight on my keyring between the front door and the bike lock, then spent the walk home taking it out of my pocket to look at it. on saturday i arrived with a fork, a flask and a plan drawn on the back of an envelope. the plan had four equal beds, a patch of strawberries and a very straight path. the actual path bends quite sharply to the left. there’s a clump of rhubarb where the strawberries were going to go, and the back corner, which i’d earmarked for beans, was under an inch of water. ##one small square i put the envelope away. there was a little patch by the shed where the soil was dry enough to crumble between my fingers, so i started there. by lunchtime i’d cleared a square about the size of a bath towel. i found a teaspoon, the top half of a china dog and three potatoes. i also learnt that if you leave your gloves on the bench while you have a cup of tea, the wind will take one of them two plots down. i’ve drawn a new plan on the other side of the envelope. so far it’s just the bend in the path, the rhubarb and a small square shaded in pencil. it’s rather nice to have somewhere to start."]
function setMenu(open) {
  nav.classList.toggle('open',open)
  toggle.setAttribute('aria-expanded',String(open))
}
toggle.addEventListener('click',()=>setMenu(!nav.classList.contains('open')))
document.addEventListener('click',e=>{
  if(!toggle.contains(e.target)) setMenu(false)
  if(e.target.closest('a') && searchBox.open) searchBox.close()
})
document.addEventListener('keydown',e=>{
  if(e.key==='Escape' && nav.classList.contains('open')) { setMenu(false); toggle.focus() }
})
function filter() {
  const terms = field.value.trim().toLowerCase().split(/\s+/)
  let count=0
  searchBox.querySelectorAll('.result').forEach((row,i)=>{
    row.hidden = !terms.every(term=>entries[i].includes(term))
    if(!row.hidden) count++
  })
  document.querySelector('#matches p').hidden = count>0
}
field.addEventListener('input',filter)
document.querySelector('.search').addEventListener('click',()=>{
  field.value=''
  filter()
  searchBox.showModal()
  field.focus()
})
searchBox.querySelector('.close').addEventListener('click',()=>searchBox.close())
searchBox.addEventListener('click',e=>{
  if(e.target===searchBox && !searchBox.matches(':hover')) searchBox.close()
})
// The single-file edition uses fragment navigation for its embedded pages.
const pages = Array.from(document.querySelectorAll('[data-page]'))
if(pages.length) {
  function route() {
    const hash = location.hash.slice(1)
    if(hash==='top') { window.scrollTo(0,0); return }
    const current = pages.find(p=>p.dataset.page===hash) || pages[0]
    const changed = current.hidden
    pages.forEach(p=>p.hidden=p!==current)
    nav.querySelectorAll('a').forEach(a=>{
      if(a.hash==='#'+current.dataset.page) a.setAttribute('aria-current','page')
      else a.removeAttribute('aria-current')
    })
    document.title=current.dataset.title+' · Plot No. 7'
    if(changed) {
      const main = current.querySelector('main')
      main.tabIndex=-1
      main.focus({preventScroll:true})
      main.removeAttribute('tabindex')
    }
    if(hash==='entries') document.querySelector('#entries').scrollIntoView({behavior:changed?'instant':'auto'})
    else window.scrollTo({top:0,behavior:'instant'})
  }
  document.querySelector('footer .inline').addEventListener('click',e=>{
    e.preventDefault()
    window.scrollTo(0,0)
  })
  window.addEventListener('hashchange',route)
  route()
}
