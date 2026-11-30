// The printable report: the button (and arriving from "Download to sign",
// ?print=1) opens the browser's print window, where it can be saved as a PDF.
document.getElementById('print-btn').addEventListener('click', () => window.print());

// "load" waits for the evidence photos, so none is missing from the paper.
if (new URLSearchParams(window.location.search).get('print') === '1') {
  window.addEventListener('load', () => window.print());
}
