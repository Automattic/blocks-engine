// Escribe entre las comillas el correo del estudio para habilitar el enlace de correo.
const correoEstudio = "";
const $ = selector => document.querySelector(selector);
const $$ = selector => Array.from(document.querySelectorAll(selector));
const format = n => String(n).padStart(2, "0");
const menuButton = $("#toggle");
function menu(open) {
  $("header").classList.toggle("open", open);
  menuButton.setAttribute("aria-expanded", String(open));
  menuButton.setAttribute("aria-label", open ? "Cerrar menú" : "Abrir menú");
}
menuButton.onclick = () => menu(menuButton.getAttribute("aria-expanded") === "false");
document.addEventListener("click", e => {
  if (!menuButton.contains(e.target)) menu(false);
});
$("header").addEventListener("focusout", e => {
  if (e.relatedTarget && !$("header").contains(e.relatedTarget)) menu(false);
});
function swipe(element, move) {
  let start;
  element.addEventListener("touchstart", event => {
    const touch = event.touches[0];
    start = event.touches.length === 1 ? [touch.clientX, touch.clientY] : null;
  }, {passive:true});
  element.addEventListener("touchend", event => {
    if (!start) return;
    const touch = event.changedTouches[0];
    const dx = touch.clientX - start[0], dy = touch.clientY - start[1];
    if (Math.abs(dx) > Math.max(50, Math.abs(dy)*1.6)) move(dx < 0 ? 1 : -1);
    start = null;
  });
}
const slides = $$(".slides img");
let current = 0;
function changeSlide(step) {
  current = (current + step + slides.length) % slides.length;
  slides.forEach((image,i) => {
    image.classList.toggle("active", i === current);
    image.setAttribute("aria-hidden", i !== current);
  });
  $("#number").textContent = format(current+1);
  $(".track").style.setProperty("--progress", current*100 + "%");
  $("#description").textContent = slides[current].alt;
}
$$(".controls button").forEach((button,i) => button.onclick = () => changeSlide(i ? 1 : -1));
swipe($(".hero"), changeSlide);

const viewer = $("#viewer");
const gallery = $$(".gallery img");
const photos = [...gallery, ...slides];
let index = 0;
function showPhoto(n) {
  index = (n + photos.length) % photos.length;
  $("#photo").src = photos[index].src;
  $("#photo").alt = photos[index].alt;
  $("#position").textContent = format(index+1) + " / " + photos.length;
  if (!viewer.open) viewer.showModal();
}
gallery.forEach((img,i) => {
  img.parentElement.setAttribute("aria-label","Ampliar foto. " + img.alt);
  img.parentElement.onclick = () => showPhoto(i);
});
$("#open-all").onclick = () => showPhoto(0);
$$("#viewer .arrows button").forEach((button,i) => button.onclick = () => showPhoto(index + (i ? 1 : -1)));
swipe(viewer, step => showPhoto(index + step));
$$("dialog").forEach(dialog => {
  dialog.querySelector(".close").onclick = () => dialog.close();
  dialog.onclick = event => { if (event.target === dialog && dialog === viewer) dialog.close(); };
});
document.addEventListener("keydown", event => {
  if (event.key === "Escape" && $("header").classList.contains("open")) {
    menu(false);
    menuButton.focus();
  }
  if (!["ArrowLeft","ArrowRight"].includes(event.key)) return;
  const step = event.key === "ArrowRight" ? 1 : -1;
  if (viewer.open) showPhoto(index+step);
  else if (!$("#draft").open && $(".hero").getBoundingClientRect().bottom > innerHeight/2 && !event.target.matches("input, textarea")) changeSlide(step);
});

const draft = $("#draft"), message = $("#draft textarea");
if (correoEstudio) {
  $("#demo").textContent = correoEstudio;
  $("#email").hidden = false;
}
$("#consulta").addEventListener("submit", e => {
  e.preventDefault();
  const data = new FormData(e.currentTarget);
  const date = data.get("fecha");
  const when = date ? date.split("-").reverse().join("/") : "Por definir";
  message.value = [
    "Hola, Alhelí. Somos " + data.get("nombres").trim() + ".",
    "Nos gustaría consultar su disponibilidad y recibir una cotización para nuestra boda.",
    "",
    "Fecha: " + when,
    "Lugar: " + (data.get("lugar").trim() || "Por definir"),
    "Correo: " + data.get("correo"),
    "", data.get("mensaje").trim()
  ].join("\n").trim();
  $("#notice").textContent = "Este mensaje aún no se ha enviado.";
  if (correoEstudio) $("#email").href = "mailto:" + correoEstudio + "?subject=Consulta%20de%20boda&body=" + encodeURIComponent(message.value);
  draft.showModal();
});
$("#copy").onclick = async () => {
  try {
    await navigator.clipboard.writeText(message.value);
    $("#notice").textContent = "Mensaje copiado al portapapeles.";
  } catch {
    message.focus();
    message.select();
    $("#notice").textContent = "Usen la opción Copiar de su dispositivo para guardar el texto seleccionado.";
  }
};
