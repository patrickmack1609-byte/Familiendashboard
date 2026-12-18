<?php

declare(strict_types=1);

namespace Familie;

/**
 * Kassenbon-Kürzel → Produkt, z. B. „BAERL. SCHEIBEN“ → Bärlauch-Käse, „H-MILCH 3,5%“ → Milch.
 *
 * Die Regeln werden bei jeder Auswertung neu angewendet: Wer hier eine Regel ergänzt,
 * verbessert damit auch alle schon eingelesenen Bons. Erste passende Regel gewinnt.
 * kids = true: kommt als Vorschlag in die Wunsch-Auswahl der Kinder, wenn es oft gekauft wird.
 */
final class Products
{
    /** @var list<array{0:string,1:string,2:string,3:bool}> [Muster, Produkt, Bild, für Kinder] */
    private const RULES = [
        // Kein Produkt
        ['/^(PFAND|LEERG|TRANSPORTBOX|PRESSEERZEUGNIS)/', '', '', false],
        // Vorrang vor den allgemeinen Regeln weiter unten
        ['/ERDBEERCHIPS|BEERENMIX CHIPS|SMOOTHIE CHIPS|ERDBEERSCHEIB|GETR\.ERDB/', 'Fruchtchips', '🍓', true],
        ['/LAYS|CHIPS/', 'Chips', '🥔', false],
        ['/SPUELMITTEL|SOMAT|FINISH|KLARSPUEL|EXC\. DUO|MASCHINENPFL|ENTKALK|ZITRONENSAEURE/', 'Spülmittel / Spülmaschine', '🧽', false],
        ['/PISTAZ/', 'Nüsse / Nussmix', '🥜', false],
        ['/BUTTERMILCH/', 'Buttermilch', '🥛', false],
        ['/GRANATAPFEL|KAKI|PASSIONSFR/', 'Exotisches Obst', '🥭', true],
        ['/LINSENWAFF|REISWAF|REISW\\.|MAISWAF|FLIPS|KNUSPERBROT/', 'Reiswaffeln / Flips', '🍘', true],
        ['/TOIPA|PREMIUM 5LG|TOILETTENP/', 'Klopapier', '🧻', false],
        ['/ROOIB|TEE\\b|DARJEELING|MESSMER/', 'Tee', '🍵', false],
        ['/HUMMUS|AUFSTRICH/', 'Hummus / Aufstrich', '🫙', false],
        ['/ERDNUSSBUTTER/', 'Erdnussbutter', '🥜', false],
        ['/VEGANE MAULT|MAULT/', 'Maultaschen / Tortellini', '🥟', true],
        ['/ANFANGSMILCH|PRE BIO COMBIOT/', 'Babymilch', '🍼', false],
        ['/H-MILCH|^MILCH\b|VOLLMILCH|BUMILCH/', 'Milch', '🥛', false],
        ['/SCHLAGRAHM|SAHNE\b/', 'Sahne', '🥛', false],
        ['/SCHMAND|SAUERRAHM|CR(EME|\.) ?FRAICH/', 'Schmand / Crème fraîche', '🥛', false],
        ['/FRUCHTZWERG/', 'Fruchtzwerge', '🥄', true],
        ['/PUDDING|MOUSSE|MILCHREIS/', 'Pudding', '🍮', true],
        ['/JOGH/', 'Joghurt', '🥛', true],
        ['/TOPFEN|QUARK/', 'Quark', '🥛', false],
        ['/BUTTER(?!GEM|BAG|KEKS)|KERRYGOLD BUTTER/', 'Butter', '🧈', false],
        ['/RAMA|PFLANZ|BECEL/', 'Margarine', '🧈', false],
        ['/EIER(?! ?MIE)/', 'Eier', '🥚', false],
        // Käse
        ['/CHEESTRING|KAESESNACK|BABYBEL|SALAKIS/', 'Käsesnack', '🧀', true],
        ['/PIZZAKAES|GOUDA GER/', 'Reibekäse', '🧀', false],
        ['/MOZZAR/', 'Mozzarella', '🧀', false],
        ['/FETA|SCHAFSKAESE/', 'Feta', '🧀', false],
        ['/HALLOUMI/', 'Halloumi', '🧀', false],
        ['/GRANA PAD|PARMIG/', 'Grana Padano', '🧀', false],
        ['/FRISCHK|ALMETTE|BRESSO|MASCARPONE|RICOTTA|BAERCH/', 'Frischkäse', '🧀', false],
        ['/BAERL/', 'Bärlauch-Käse', '🧀', false],
        ['/CAMEMB|OFENKAESE/', 'Camembert / Ofenkäse', '🧀', false],
        ['/BERGK|BERGBLUMEN|REBELL|ALPKAES|ALPENBLU|BERGFRUEHL|TILSITER|EMMENTAL|MANCHEGO|CHEDD|RACLETTE|SCHEIBEN (PAPRIKA|PFEFFER)|BIERKAESE|WILDBLUME|HEISSE LIEBE|LANDLIEBE|BERG REBELL|GERAMONT|ALBRAY/', 'Käse', '🧀', false],
        // Wurst, Fleisch, Fisch
        ['/SALAMISTICK|MINI SALAMI/', 'Salamisticks', '🥓', true],
        ['/WIENER|WUERSTCHEN|WUERSTL|NUERNB|NEUBURGER|KINDERINI|WEISSWURST/', 'Würstchen', '🌭', true],
        ['/LYON|FLEISCHWURST|GELBWURST|LEBERWURST|FINESSE|SONNTAGSFR|SCHINKENPLATTE/', 'Lyoner / Aufschnitt', '🥓', true],
        ['/SALAMI/', 'Salami', '🥓', false],
        ['/PROSCIUTTO|SCHINKEN|PARMASCH|BACON/', 'Schinken', '🥓', false],
        ['/FLEISCHKAES|LEBERKAE/', 'Leberkäse', '🥩', true],
        ['/HAEHN|HA-BRUST|HA-INNEN|FILETSPIESS/', 'Hähnchen', '🍗', false],
        ['/HACK(?!.*VEG)/', 'Hackfleisch', '🥩', false],
        ['/FISCHSTAEBCHEN/', 'Fischstäbchen', '🐟', true],
        ['/LACHS/', 'Lachs', '🐟', false],
        ['/THUNFISCH/', 'Thunfisch', '🐟', false],
        ['/SARDELL|MAKREL|FORELL|GARN/', 'Fisch (Sardellen, Makrele …)', '🐟', false],
        ['/TOFU|VEGAN|VEG\.|VEGGIE|ERBSENPROT/', 'Tofu / Veggie', '🌱', false],
        // Obst
        ['/BANANE/', 'Bananen', '🍌', true],
        ['/APFELMUS|HIPP APFEL/', 'Apfelmus / Quetschie', '🍎', true],
        ['/APFEL|SNACK GALA/', 'Äpfel', '🍎', true],
        ['/BIRNE/', 'Birnen', '🍐', true],
        ['/HEIDELB/', 'Heidelbeeren', '🫐', true],
        ['/ERDBEER(?!.*JOGH)/', 'Erdbeeren', '🍓', true],
        ['/HIMBEER|BROMBEER|JOHANNISB|NORDISCHE BEEREN/', 'Himbeeren / Beeren', '🫐', true],
        ['/TRAUB|SULTANA/', 'Trauben', '🍇', true],
        ['/MANGO/', 'Mango', '🥭', true],
        ['/MELON|WASSERMEL|MEL\. WASSER/', 'Melone', '🍉', true],
        ['/KIWI/', 'Kiwi', '🥝', true],
        ['/ANANAS/', 'Ananas', '🍍', true],
        ['/CLEM|MANDARIN|^ORANGE/', 'Mandarinen', '🍊', true],
        ['/PFIRSICH|NEKTARIN|APRIKOSE(?!.*RIEGEL)|ZWETSCH|KIRSCHE/', 'Steinobst', '🍑', true],
        ['/ZITRONE|LIMETTE|CITRONENS/', 'Zitronen', '🍋', false],
        ['/AVOCADO/', 'Avocado', '🥑', false],
        ['/DATTEL/', 'Datteln', '🌴', true],
        // Gemüse
        ['/GURKE(?!N)|GURKE MINI|GURKE GQB/', 'Gurke', '🥒', true],
        ['/GEWUERZGUR|BROTZEITGURK|GUERKCHEN|GEWK/', 'Gewürzgurken', '🥒', false],
        ['/TOMATENMARK/', 'Tomatenmark', '🍅', false],
        ['/TOMATEN STUECK|TOM\. STCK|PASSATA/', 'Dosentomaten / Passata', '🥫', false],
        ['/TOMATE|TOM\.|ROMARISPEN|CHERRYROMA/', 'Tomaten', '🍅', false],
        ['/PAPRIKA SAUCE/', 'Paprika-Sauce', '🥫', false],
        ['/PAPRIKA(?! LYON)/', 'Paprika', '🫑', true],
        ['/SUPPENGRUEN/', 'Suppengrün', '🥕', false],
        ['/KAROTTE/', 'Karotten', '🥕', true],
        ['/KOHLRABI/', 'Kohlrabi', '🥬', true],
        ['/BROCCOLI/', 'Brokkoli', '🥦', false],
        ['/BLUMENKOHL/', 'Blumenkohl', '🥦', false],
        ['/ZUCCHINI/', 'Zucchini', '🥒', false],
        ['/CHAMP(?!AGNER)|PILZ/', 'Champignons', '🍄', false],
        ['/LAUCHZW|PORREE/', 'Lauch / Frühlingszwiebeln', '🧅', false],
        ['/ZWIEBEL/', 'Zwiebeln', '🧅', false],
        ['/KNOBL/', 'Knoblauch', '🧄', false],
        ['/SUESSKART/', 'Süßkartoffeln', '🍠', false],
        ['/KARTOF|KART\. /', 'Kartoffeln', '🥔', false],
        ['/SALAT|RUCOLA|SPINAT|SPI\.|CHICOREE/', 'Salat / Spinat', '🥬', false],
        ['/RADIESCHEN/', 'Radieschen', '🌶️', false],
        ['/SELLERIE|FENCHEL|ROTKOHL|ROSENKOHL|ROTE BETE|INGWER/', 'Sonstiges Gemüse', '🥬', false],
        ['/(?<!KICHER)ERBSEN|KAISERSCHOT/', 'Erbsen', '🫛', false],
        ['/MAIS(?!.*WAF)/', 'Mais', '🌽', true],
        ['/KIDNEY|KICHERERBS/', 'Bohnen / Kichererbsen', '🫘', false],
        ['/OLIVEN/', 'Oliven', '🫒', false],
        ['/HOKKAIDO|KUERBIS(?!KERN)/', 'Kürbis', '🎃', false],
        // Brot und Backen
        ['/SANDWICH|TOAST/', 'Toast / Sandwichbrot', '🍞', false],
        ['/BREZ|LAUGEN/', 'Brezen', '🥨', true],
        ['/BAGEL/', 'Bagels', '🥯', true],
        ['/TORTILL|WRAP|FLADENBROT/', 'Wraps / Tortillas', '🌯', false],
        ['/BROET|BROT|BUNS|BAGUETT/', 'Brot / Semmeln', '🥖', false],
        ['/MEHL|GRIESS/', 'Mehl', '🌾', false],
        ['/HEFE/', 'Hefe', '🍞', false],
        ['/SEMMELWUERF/', 'Semmelwürfel', '🍞', false],
        ['/BLAETTERTEIG|BACKTEIG/', 'Blätterteig', '🥐', false],
        ['/ZUCKER|BACKPULVER|NATRON|VANILLE|KUVERT|SCHOKOTROEPF|DEKOR|AGAVEN/', 'Backzutaten', '🧁', false],
        ['/HAFERFLOCK|MUESLI|CORNY|HAFERKR/', 'Haferflocken / Müsli', '🥣', false],
        // Nudeln, Reis
        ['/FUSILLI|MACCHERONI|PENNE|FARFALLE|TORTI\b|SPAGHETTI|GNOCCHETTI|TYROLINI|NUDELN|SEHRIYE|LASAGNE/', 'Nudeln', '🍝', true],
        ['/TORTELLONI|SCHUPF|GNOCCHI|SPIN\. RIC|SPAETZLE|KNOEDEL/', 'Maultaschen / Tortellini', '🥟', true],
        ['/RISOTTO|BASMATI|REIS(?!W|PAP)|COUSCOUS/', 'Reis / Couscous', '🍚', false],
        ['/PIZZA|PICCOLINI/', 'Pizza', '🍕', true],
        ['/KROKETT|REIBEKUCH|BUTTERGEM|6-KRAEUT|PETERSIL/', 'Tiefkühlgemüse / Beilagen', '🧊', false],
        // Süßes und Snacks
        ['/SMILES|BIFF/', 'Kartoffel-Snack', '🥔', true],
        ['/CASHEW|MANDEL|NUSS|NUESS|FITNESS MISCH|GENUSS MIX|PROTEIN MIX|VERWOEHNER|TEXAS MIX|CARAMEL|KARAMEL/', 'Nüsse / Nussmix', '🥜', false],
        ['/HARIBO|KATJES|GOLDBAER|DRACHENZ|SCHNUERE|FLUTSCH|WINE GUM/', 'Gummibärchen', '🍬', true],
        ['/SCHOKO|KINDER|NUTELLA|HANUTA|KNOPPERS|DAIM|TOFFIFEE|YOGURETTE|MIKADO|GOLDHASE|SCHMUNZELHASE|BUENO|ESN|PROTINELLA|FULFIL/', 'Schokolade', '🍫', true],
        ['/KEKS|COOKIE|LEIBNIZ|BISCUIT|RIEGEL|SPEKULATIUS/', 'Kekse', '🍪', true],
        ['/PIRULO|EIS\b|CAPRI/', 'Eis', '🍦', true],
        ['/KAKAO/', 'Kakao', '🍫', true],
        // Getränke
        ['/LIMO|SCHWIP|SAFT(?!.*ZITRON)/', 'Limo / Saft', '🧃', false],
        ['/CAFE|KAFFEE|AROMATICO|FLATWHITE/', 'Kaffee', '☕', false],
        ['/RIESL|SEKT|FREIXENET|ROTWEIN|WEIN\b/', 'Wein / Sekt', '🍷', false],
        // Würzen
        ['/SENF/', 'Senf', '🌭', false],
        ['/MAYO|SAUCE|HARISSA|BALSAM|ESSIG|SOJA|WUERZE|PFEFFER|PAPR\.EDEL|OREGANO|BASILIKUM|THYMIAN|KUEMMEL|SALZ\b|JODSALZ|DILL|SCHNITTLAUCH|MEERR/', 'Gewürze / Saucen', '🧂', false],
        ['/OEL\b|SESAMOEL|RAPSOEL|KOKOSMILCH/', 'Öl / Kokosmilch', '🫗', false],
        // Haushalt und Drogerie
        ['/KUECTUE|TOLLE ROLLE|ZEWA|KUECHENR/', 'Küchenrolle', '🧻', false],
        ['/TEMPO|ULTRA SENSES|FEUCHTT/', 'Taschentücher / Feuchttücher', '🤧', false],
        ['/SCHWAMM|TOPFREINIG/', 'Schwammtücher', '🧽', false],
        ['/SAGROTAN|PERSIL|MEGAPERLS|WASCHM/', 'Waschmittel', '🧺', false],
        ['/WC|BAD-REINIG|REINIGER|ALLZWECK|DRANO/', 'Putzmittel', '🧴', false],
        ['/MUELLBEUT|MUELLBTL/', 'Müllbeutel', '🗑️', false],
        ['/BACKPAP|ALUMINIUM|FOLIE/', 'Backpapier / Folie', '📜', false],
        ['/SERVIETTEN|KERZE|TO-GO/', 'Servietten / Party', '🎉', false],
        ['/ZAHN|ELMEX|RASIER|WATTE|NIVEA|BINDE|ULTRAB/', 'Drogerie', '🪥', false],
    ];

    /** @return array{name:string,image:string,kids:bool}|null null = kein Produkt (Pfand, Leergut …) */
    public static function normalize(string $raw): ?array
    {
        $key = mb_strtoupper(trim($raw));
        foreach (self::RULES as [$pattern, $name, $image, $kids]) {
            if (preg_match($pattern, $key)) {
                return $name === '' ? null : ['name' => $name, 'image' => $image, 'kids' => $kids];
            }
        }
        // Unbekannt: Bon-Text lesbar machen („BIO CHIA SAMEN“ → „Bio Chia Samen“)
        $name = mb_convert_case(mb_strtolower($key), MB_CASE_TITLE);
        $name = strtr($name, ['Ae' => 'Ä', 'Oe' => 'Ö', 'Ue' => 'Ü', 'ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü']);
        return ['name' => $name, 'image' => '🛒', 'kids' => false];
    }
}
