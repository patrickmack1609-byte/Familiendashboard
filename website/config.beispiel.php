<?php
// Kopieren nach config.php und ausfüllen. config.php kommt nicht ins Git.
return [
  'empfaenger' => 'anfrage@eure-domain.de',   // hier kommen die Anfragen an
  'absender'   => 'webseite@eure-domain.de',  // muss ein Postfach auf der Strato-Domain sein
  'salz'       => 'beliebiger-langer-text',   // für die IP-Bremse, frei wählbar
];
