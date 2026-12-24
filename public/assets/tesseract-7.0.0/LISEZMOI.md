# Tesseract, lecture de texte dans une image

Bibliothèque extérieure, copiée sans modification depuis npm et servie par le
site : rien n'est chargé depuis un autre serveur. Utilisée seulement par
`assets/photo-read.js`, sur la page de relecture d'un dépôt fait par photo.

| Fichier | Paquet npm | Licence |
|---|---|---|
| `tesseract.min.js`, `worker.min.js` | `tesseract.js` 7.0.0 (`dist/`) | Apache 2.0 |
| `tesseract-core-simd-lstm.wasm.js` | `tesseract.js-core` 7.0.0 | Apache 2.0 |
| `eng.traineddata.gz` | `@tesseract.js-data/eng` 1.0.0 (`4.0.0_best_int/`) | voir ci-dessous |
| `fra.traineddata.gz` | `@tesseract.js-data/fra` 1.0.0 (`4.0.0_best_int/`) | voir ci-dessous |

Les paquets de langues sont publiés sous licence MIT ; les données viennent de
`tessdata_best`, du projet Tesseract, sous licence Apache 2.0. Texte des
licences : `LICENSE.txt`.

Pour mettre à jour : créer un dossier au nom de la nouvelle version (les
navigateurs gardent l'ancien en cache), changer `OUTIL` dans `photo-read.js`,
puis relancer `node tests/test_photo_reading_browser.js`.
