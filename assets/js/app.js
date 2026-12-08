/**
 * ============================================================================
 * NexaNet IT — Script JavaScript vanilla léger (aucune dépendance externe)
 * ============================================================================
 *
 * Interactions prises en charge :
 *  - Compteur de caractères dynamique sur la lettre de motivation
 *  - Zone de dépôt de CV interactive (clic + glisser-déposer + aperçu du fichier)
 *  - Prévention de double soumission du formulaire de candidature
 *  - Affichage / masquage du mot de passe sur la page de connexion admin
 *  - Confirmation avant suppression d'une candidature dans l'espace recruteur
 *  - Filtrage instantané de la liste des candidatures dans l'espace recruteur
 */

(function () {
    'use strict';

    /**
     * Formate une taille de fichier en octets pour l'aperçu utilisateur.
     * @param {number} bytes
     * @returns {string}
     */
    function formatFileSize(bytes) {
        if (bytes < 1024) {
            return bytes + ' o';
        }
        if (bytes < 1048576) {
            return (bytes / 1024).toFixed(1).replace('.', ',') + ' Ko';
        }
        return (bytes / 1048576).toFixed(2).replace('.', ',') + ' Mo';
    }

    // ========================================================================
    // 1. Compteur de caractères de la lettre de motivation (index.php)
    // ========================================================================
    var motivationField = document.getElementById('motivation');
    var motivationCounter = document.getElementById('motivation-counter');

    if (motivationField && motivationCounter) {
        var maxChars = parseInt(motivationField.getAttribute('maxlength') || '5000', 10);

        var updateCounter = function () {
            var count = motivationField.value.length;
            motivationCounter.textContent = count.toLocaleString('fr-FR') + ' / ' + maxChars.toLocaleString('fr-FR') + ' caractères';
        };

        motivationField.addEventListener('input', updateCounter);
        updateCounter();
    }

    // ========================================================================
    // 2. Zone d'import de CV avec glisser-déposer (index.php)
    // ========================================================================
    var cvInput = document.getElementById('cv');
    var cvDropzone = document.getElementById('cv-dropzone');
    var cvLabel = document.getElementById('cv-filename-label');

    if (cvInput && cvDropzone && cvLabel) {
        var defaultLabel = cvLabel.textContent;

        var updateSelectedFile = function () {
            if (cvInput.files && cvInput.files.length > 0) {
                var file = cvInput.files[0];
                cvLabel.textContent = file.name + ' (' + formatFileSize(file.size) + ')';
                cvDropzone.classList.add('has-file');
            } else {
                cvLabel.textContent = defaultLabel;
                cvDropzone.classList.remove('has-file');
            }
        };

        cvInput.addEventListener('change', updateSelectedFile);

        ['dragenter', 'dragover'].forEach(function (eventName) {
            cvDropzone.addEventListener(eventName, function (event) {
                event.preventDefault();
                cvDropzone.classList.add('is-dragover');
            });
        });

        ['dragleave', 'drop'].forEach(function (eventName) {
            cvDropzone.addEventListener(eventName, function (event) {
                event.preventDefault();
                cvDropzone.classList.remove('is-dragover');
            });
        });

        cvDropzone.addEventListener('drop', function (event) {
            if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files.length > 0) {
                try {
                    cvInput.files = event.dataTransfer.files;
                } catch (err) {
                    // Certains navigateurs anciens bloquent l'assignation directe de input.files
                }
                updateSelectedFile();
            }
        });
    }

    // ========================================================================
    // 3. Feedback de soumission sur le formulaire de candidature (index.php)
    // ========================================================================
    var applicationForm = document.getElementById('application-form');
    var submitBtn = document.getElementById('submit-btn');

    if (applicationForm && submitBtn) {
        applicationForm.addEventListener('submit', function () {
            if (typeof applicationForm.checkValidity === 'function' && !applicationForm.checkValidity()) {
                return;
            }
            submitBtn.disabled = true;
            submitBtn.textContent = 'Envoi en cours...';
        });
    }

    // ========================================================================
    // 4. Bouton Afficher / Masquer le mot de passe (admin.php)
    // ========================================================================
    var toggleButtons = document.querySelectorAll('[data-toggle-password]');
    toggleButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            var targetId = button.getAttribute('data-toggle-password');
            var input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }
            var isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            button.textContent = isPassword ? 'Masquer' : 'Afficher';
        });
    });

    // ========================================================================
    // 5. Confirmation avant suppression d'une candidature (admin.php)
    // ========================================================================
    var confirmForms = document.querySelectorAll('form[data-confirm]');
    confirmForms.forEach(function (form) {
        form.addEventListener('submit', function (event) {
            var message = form.getAttribute('data-confirm') || 'Confirmer cette action ?';
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });

    // ========================================================================
    // 6. Filtrage instantané des candidatures (admin.php)
    // ========================================================================
    var searchInput = document.getElementById('candidate-search');
    var candidatesList = document.getElementById('candidates-list');
    var noResultsBox = document.getElementById('no-search-results');

    if (searchInput && candidatesList) {
        var cards = Array.prototype.slice.call(candidatesList.querySelectorAll('.candidate-card'));

        searchInput.addEventListener('input', function () {
            var query = searchInput.value.trim().toLowerCase();
            var visibleCount = 0;

            cards.forEach(function (card) {
                var haystack = card.getAttribute('data-search') || '';
                var matches = query === '' || haystack.indexOf(query) !== -1;
                card.classList.toggle('is-hidden', !matches);
                if (matches) {
                    visibleCount++;
                }
            });

            if (noResultsBox) {
                noResultsBox.classList.toggle('is-hidden', visibleCount > 0);
            }
        });
    }
})();
