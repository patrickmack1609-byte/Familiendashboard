<?php
// Kopieren nach config.php und ausfüllen. config.php kommt nicht ins Git.
return [
  'empfaenger' => 'anfragen@familie-mack.net', // hier kommen die Anfragen an
  'absender'   => 'webseite@familie-mack.net', // Postfach auf der Strato-Domain, sonst landen Mails im Spam
  'salz'       => 'beliebiger-langer-text',   // für die IP-Bremse, frei wählbar
];
