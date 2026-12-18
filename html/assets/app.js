import './stimulus_bootstrap.js';
import 'bootstrap/dist/css/bootstrap.min.css';
import 'bootstrap';
import './confirm_dialog.js';
import './row_edit.js';
import './flash_toast.js';
import './lock_toggle.js';

// Liefert der Server statt des Turbo-Frames eine Fehlerseite (z. B. 403), diese als ganze Seite
// anzeigen statt der nichtssagenden Meldung „Content missing“.
document.addEventListener('turbo:frame-missing', (event) => {
    event.preventDefault();
    event.detail.visit(event.detail.response);
});
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */
import './styles/app.css';

console.log('This log comes from assets/app.js - welcome to AssetMapper! 🎉');
