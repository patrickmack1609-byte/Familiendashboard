<?php
// Kopieren nach config.php und ausfüllen. config.php kommt nicht ins Git.
return [
  'empfaenger' => 'kontakt@appwerkstatt.info', // hier kommen die Anfragen an
  'absender'   => 'kontakt@appwerkstatt.info', // Postfach auf der bei Strato gehosteten Domain, sonst landen Mails im Spam
  'salz'       => 'beliebiger-langer-text',   // für die IP-Bremse, frei wählbar
];
