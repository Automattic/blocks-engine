// Switches every label on the page between languages, and reads a label aloud when tapped.
// Without this script the page still works and stays in Spanish.
(function () {
  var words = {
    "book": {
      "es": "el libro",
      "fr": "le livre",
      "it": "il libro",
      "de": "das Buch",
      "pt": "o livro",
      "ja": "本",
      "en": "the book"
    },
    "key": {
      "es": "la llave",
      "fr": "la clé",
      "it": "la chiave",
      "de": "der Schlüssel",
      "pt": "a chave",
      "ja": "かぎ",
      "en": "the key"
    },
    "coffeepot": {
      "es": "la cafetera",
      "fr": "la cafetière",
      "it": "la caffettiera",
      "de": "die Kaffeekanne",
      "pt": "a cafeteira",
      "ja": "コーヒーポット",
      "en": "the coffee pot"
    },
    "cup": {
      "es": "la taza",
      "fr": "la tasse",
      "it": "la tazza",
      "de": "die Tasse",
      "pt": "a chávena",
      "ja": "カップ",
      "en": "the cup"
    },
    "spoon": {
      "es": "la cuchara",
      "fr": "la cuillère",
      "it": "il cucchiaio",
      "de": "der Löffel",
      "pt": "a colher",
      "ja": "スプーン",
      "en": "the spoon"
    },
    "milk": {
      "es": "la leche",
      "fr": "le lait",
      "it": "il latte",
      "de": "die Milch",
      "pt": "o leite",
      "ja": "牛乳",
      "en": "the milk"
    },
    "egg": {
      "es": "el huevo",
      "fr": "l’œuf",
      "it": "l’uovo",
      "de": "das Ei",
      "pt": "o ovo",
      "ja": "たまご",
      "en": "the egg"
    },
    "bread": {
      "es": "el pan",
      "fr": "le pain",
      "it": "il pane",
      "de": "das Brot",
      "pt": "o pão",
      "ja": "パン",
      "en": "the bread"
    },
    "lemon": {
      "es": "el limón",
      "fr": "le citron",
      "it": "il limone",
      "de": "die Zitrone",
      "pt": "o limão",
      "ja": "レモン",
      "en": "the lemon"
    },
    "orange": {
      "es": "la naranja",
      "fr": "l’orange",
      "it": "l’arancia",
      "de": "die Orange",
      "pt": "a laranja",
      "ja": "オレンジ",
      "en": "the orange"
    },
    "tomato": {
      "es": "el tomate",
      "fr": "la tomate",
      "it": "il pomodoro",
      "de": "die Tomate",
      "pt": "o tomate",
      "ja": "トマト",
      "en": "the tomato"
    },
    "eggplant": {
      "es": "la berenjena",
      "fr": "l’aubergine",
      "it": "la melanzana",
      "de": "die Aubergine",
      "pt": "a beringela",
      "ja": "なす",
      "en": "the eggplant"
    },
    "suitcase": {
      "es": "la maleta",
      "fr": "la valise",
      "it": "la valigia",
      "de": "der Koffer",
      "pt": "a mala",
      "ja": "スーツケース",
      "en": "the suitcase"
    },
    "ticket": {
      "es": "el billete",
      "fr": "le billet",
      "it": "il biglietto",
      "de": "die Fahrkarte",
      "pt": "o bilhete",
      "ja": "きっぷ",
      "en": "the ticket"
    },
    "hat": {
      "es": "el sombrero",
      "fr": "le chapeau",
      "it": "il cappello",
      "de": "der Hut",
      "pt": "o chapéu",
      "ja": "ぼうし",
      "en": "the hat"
    },
    "fish": {
      "es": "el pescado",
      "fr": "le poisson",
      "it": "il pesce",
      "de": "der Fisch",
      "pt": "o peixe",
      "ja": "魚",
      "en": "the fish"
    },
    "fork": {
      "es": "el tenedor",
      "fr": "la fourchette",
      "it": "la forchetta",
      "de": "die Gabel",
      "pt": "o garfo",
      "ja": "フォーク",
      "en": "the fork"
    },
    "plate": {
      "es": "el plato",
      "fr": "l’assiette",
      "it": "il piatto",
      "de": "der Teller",
      "pt": "o prato",
      "ja": "お皿",
      "en": "the plate"
    },
    "step1": {
      "es": "cuchara",
      "fr": "cuillère",
      "it": "cucchiaio",
      "de": "Löffel",
      "pt": "colher",
      "ja": "スプーン",
      "en": "spoon"
    },
    "step2": {
      "es": "la cuchara",
      "fr": "la cuillère",
      "it": "il cucchiaio",
      "de": "der Löffel",
      "pt": "a colher",
      "ja": "このスプーン",
      "en": "the spoon"
    },
    "step3": {
      "es": "una cuchara limpia",
      "fr": "une cuillère propre",
      "it": "un cucchiaio pulito",
      "de": "ein sauberer Löffel",
      "pt": "uma colher limpa",
      "ja": "きれいなスプーン",
      "en": "a clean spoon"
    },
    "step4": {
      "es": "¿Me trae una cuchara limpia, por favor?",
      "fr": "Je peux avoir une cuillère propre, s’il vous plaît ?",
      "it": "Mi porta un cucchiaio pulito, per favore?",
      "de": "Kann ich bitte einen sauberen Löffel haben?",
      "pt": "Pode trazer-me uma colher limpa, por favor?",
      "ja": "きれいなスプーンをください。",
      "en": "Could I have a clean spoon, please?"
    }
  };
  var voices = { es: "es-ES", fr: "fr-FR", it: "it-IT", de: "de-DE", pt: "pt-PT", ja: "ja-JP" };
  var canSpeak = "speechSynthesis" in window;
  var language = "es";
  var labels = document.querySelectorAll("[data-word]");

  function show(el, code) {
    el.textContent = words[el.dataset.word][code];
    el.lang = code;
  }

  function setLanguage(code) {
    language = code;
    labels.forEach(function (el) { show(el, code); });
    // Japanese has no word for "the", so step two teaches "this" instead.
    document.querySelector('[data-gloss="step2"]').textContent = code === "ja" ? "this spoon" : words.step2.en;
  }

  document.querySelectorAll('input[name="language"]').forEach(function (input) {
    input.addEventListener("change", function () { setLanguage(input.value); });
    if (input.checked) setLanguage(input.value);
  });

  document.querySelectorAll("button.label").forEach(function (button) {
    button.addEventListener("click", function () {
      var toEnglish = button.lang !== "en";
      show(button, toEnglish ? "en" : language);
      if (toEnglish && canSpeak) {
        var line = new SpeechSynthesisUtterance(words[button.dataset.word][language]);
        line.lang = voices[language];
        line.rate = 0.85;
        speechSynthesis.cancel();
        speechSynthesis.speak(line);
      }
    });
  });

  if (!canSpeak) document.querySelector(".hint").textContent = "Tap a label to see the English.";
  document.documentElement.classList.add("ready");
})();
