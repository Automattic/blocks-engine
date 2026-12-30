'use strict';
const $ = selector => document.querySelector(selector);
const menu = $('#menu'), toggle = $('#toggle');
function setMenu(open) {
  menu.classList.toggle('open',open);
  toggle.setAttribute('aria-expanded',String(open));
}
toggle.onclick = () => setMenu(!menu.classList.contains('open'));
document.addEventListener('click',e => { if(!toggle.contains(e.target)) setMenu(false); });
document.addEventListener('keydown',e => {
  if(e.key==='Escape' && menu.classList.contains('open')) { setMenu(false); toggle.focus(); }
});

const motes = $('.embers');
for(let i=0;i<34;i++){
  const particle = document.createElement('i');
  particle.style.cssText = 'left:'+ (Math.random()*100)+'%;bottom:'+ (Math.random()*20)+'%;animation-delay:-'+(Math.random()*10)+'s;animation-duration:'+(5+Math.random()*6)+'s';
  motes.append(particle);
}

// Filtered noise swells gently like waves. No audio loads or plays until requested.
let audio;
const sound = $('.sound');
function makeSurf(){
  const context = new (window.AudioContext || window.webkitAudioContext)();
  const sample = context.createBuffer(2, context.sampleRate*8, context.sampleRate);
  for(let ch=0;ch<2;ch++){
    const data = sample.getChannelData(ch);
    for(let i=0;i<data.length;i++) data[i]=Math.random()*2-1;
  }
  const waves=context.createBufferSource(), filter=context.createBiquadFilter();
  waves.buffer=sample;
  waves.loop=true;
  filter.type='lowpass';
  filter.frequency.value=580;
  filter.Q.value=-4;
  const volume=context.createGain();
  volume.gain.value=.20;
  waves.connect(filter).connect(volume).connect(context.destination);
  const tide=context.createOscillator(), depth=context.createGain();
  tide.frequency.value=.135;
  depth.gain.value=.11;
  tide.connect(depth).connect(volume.gain);
  tide.start(); waves.start();
  return context;
}
sound.onclick = async () => {
  const on = sound.getAttribute('aria-pressed')==='false';
  try{
    if(!audio) audio=makeSurf();
    if(on) await audio.resume();
    else await audio.suspend();
    sound.setAttribute('aria-pressed',String(on));
    sound.querySelector('span').textContent=on?'Sound on':'Sound off';
  } catch {
    sound.querySelector('span').textContent='Audio unavailable';
    sound.disabled=true;
  }
};

const viewer=$('#viewer'), scene=$('#scene'), label=$('#label'), mode=$('#mode');
const shots=Array.from(document.querySelectorAll('.art'),button=>({
  name:button.querySelector('span').textContent,
  src:button.querySelector('img').src,
  alt:button.querySelector('img').alt
}));
let index=0;
function picture(i){
  index=(i+shots.length)%shots.length;
  scene.src=shots[index].src;
  scene.alt=shots[index].alt;
  label.textContent=shots[index].name+' · '+(index+1)+' / '+shots.length;
}
document.querySelectorAll('.art').forEach(button=>button.onclick=()=>{
  viewer.classList.remove('playing');
  mode.textContent='Art gallery';
  viewer.setAttribute('aria-label',mode.textContent);
  picture(Number(button.dataset.scene));
  viewer.showModal();
});
$('#next').onclick=()=>picture(index+1);
$('#previous').onclick=()=>picture(index-1);
$('#close').onclick=()=>viewer.close();
viewer.onclick=e=>{
  if(e.target!==viewer) return;
  const r=viewer.getBoundingClientRect();
  if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom) viewer.close();
};
viewer.onkeydown=e=>{
  if(viewer.classList.contains('playing')) return;
  if(e.key==='ArrowLeft') picture(index-1);
  if(e.key==='ArrowRight') picture(index+1);
};

const sequence=[
  [4,'Every dusk, the keepers lit the way.'],
  [1,'One night, the beacons went dark.'],
  [2,'But beneath the islands…'],
  [3,'…an older light was waking.'],
  [0,'Duskbound  ✦  Coming 2027']
];
const seek=$('#seek'), pause=$('#pause'), clock=$('#clock'), caption=$('#caption');
let position=0, startTime=0, frame=0, lastShot=-1, running=false;
const duration=sequence.length*4;
function render(seconds){
  position=Math.min(duration,seconds);
  const n=Math.min(sequence.length-1,Math.floor(position/4));
  if(n!==lastShot){
    const [asset,line]=sequence[n];
    picture(asset);
    caption.textContent=line;
    lastShot=n;
  }
  seek.value=position;
  clock.textContent='0:'+String(Math.floor(position)).padStart(2,'0')+' / 0:20';
}
function stop(){
  running=false;
  cancelAnimationFrame(frame);
  pause.textContent=position>=duration?'Replay':'Play';
}
function tick(){
  render((performance.now()-startTime)/1000);
  if(position>=duration) stop();
  else frame=requestAnimationFrame(tick);
}
function play(){
  running=true;
  pause.textContent='Pause';
  if(position>=duration) position=0;
  startTime=performance.now()-position*1000;
  tick();
}
$('#teaser').onclick=()=>{
  viewer.classList.add('playing');
  mode.textContent='Concept teaser';
  viewer.setAttribute('aria-label',mode.textContent);
  lastShot=-1;
  position=0;
  viewer.showModal();
  play();
};
pause.onclick=()=>running?stop():play();
seek.oninput=()=>{
  render(Number(seek.value));
  startTime=performance.now()-position*1000;
  if(!running||position>=duration) stop();
};
viewer.onclose=stop;
