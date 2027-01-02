// Keep the existing browser entry point while the cases live in one canvas test.
import { runLayers } from "./editor-layer-parity-browser.mjs";

await runLayers(["scroll effect and negative margin"]);
