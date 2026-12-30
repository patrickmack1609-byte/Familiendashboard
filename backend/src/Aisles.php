<?php
declare(strict_types=1);

namespace Familie;

/**
 * Abteilungen im Supermarkt: sortiert die Einkaufsliste so, wie man durch den Markt läuft.
 *
 * Reihenfolge ändern: die Blöcke in AISLES umstellen, sonst ist nichts nötig. Nichts davon wird gespeichert,
 * jede Änderung hier wirkt sofort auch für Einträge, die schon auf der Liste stehen.
 *
 * Zuordnung: Im Deutschen steht das Wichtige hinten („Erdbeerjoghurt“ ist Joghurt, „Butterkekse“ sind Kekse),
 * darum gewinnt das Stichwort, das im Wort am weitesten hinten endet, bei Gleichstand das längere („Reis“ vor „Eis“).
 * Bei mehreren Wörtern zählt das letzte, Obst und andere Geschmacksrichtungen aber nur, wenn sonst nichts passt
 * („Joghurt Erdbeere“). Stichwörter ohne Umlaute, in der Einzahl.
 */
final class Aisles
{
    private const OTHER = 'sonstiges';
    private const FROZEN = 'tiefkuehl';

    /** @var array<string,array{0:string,1:string,2:string}> Schlüssel => [Name, Bild, Stichwörter] in Laufrichtung */
    private const AISLES = [
        'obst' => ['Obst & Gemüse', '🥦', 'obst gemuese apfel aepfel banane birne traube beere erdbeer himbeer heidelbeer blaubeer brombeer
            johannisbeer kirsche pfirsich nektarine aprikose zwetschge pflaume steinobst mango melone kiwi ananas mandarine clementine orange
            zitrone limette grapefruit granatapfel kaki feige passionsfrucht avocado gurke tomate paprika karotte moehre gelberuebe kohlrabi brokkoli broccoli
            blumenkohl zucchini aubergine champignon pilz lauch porree zwiebel schalotte knoblauch kartoffel suesskartoffel salat rucola
            spinat radieschen rettich sellerie fenchel kohl kraut wirsing spargel mangold rotebete ingwer kuerbis hokkaido maiskolben suppengruen zuckerschote chicoree
            kresse romana petersilie schnittlauch basilikum dill minze koriander rosmarin kraeuter peperoni pastinake'],
        'kuehl' => ['Kühlregal', '🥟', 'maultasche tortellini tortelloni gnocchi schupfnudel spaetzle knoedel teig blaetterteig pizzateig
            tofu veggie hummus aufstrich tzatziki kartoffelsalat eiersalat nudelsalat fleischsalat wurstsalat krautsalat'],
        'brot' => ['Brot, Backwaren & Eier', '🥖', 'ei brot broetchen semmel breze brezel laugenstange baguette toast toastbrot sandwich bagel croissant
            kuchen krapfen wrap tortilla fladenbrot knaeckebrot zwieback zopf bun weckerl ciabatta stollen strudel muffin donut'],
        'fleisch' => ['Wurst, Fleisch & Fisch', '🥩', 'wurst wuerstchen wuerstl wiener aufschnitt lyoner salami salamistick schinken speck bacon
            leberkaese fleischkaese fleisch hackfleisch hack haehnchen huhn huehnchen pute schnitzel steak gulasch braten rind schwein
            filet kotelett bratwurst fisch lachs forelle garnele raeucherlachs mortadella leberwurst cevapcici burger'],
        'kaese' => ['Käse', '🧀', 'kaese bergkaese reibekaese frischkaese mozzarella feta schafskaese hirtenkaese halloumi parmesan padano gouda emmentaler
            cheddar camembert brie raclette mascarpone ricotta babybel kaesesnack philadelphia bresso obatzda edamer tilsiter'],
        'milch' => ['Milchprodukte', '🥛', 'milch buttermilch hafermilch sahne schlagsahne schlagrahm rahm schmand sauerrahm fraiche joghurt
            jogurt skyr quark topfen pudding fruchtzwerg actimel kefir butter margarine hefe haferdrink'],
        'fruehstueck' => ['Frühstück, Kaffee & Tee', '☕', 'muesli haferflocke flocke cornflake cereal granola porridge marmelade konfituere honig nutella
            nussnougatcreme schokocreme ahornsirup erdnussbutter kaffee kaffeebohne espresso kaffeepad kaffeekapsel tee kakao kaba'],
        'backen' => ['Backzutaten', '🧁', 'mehl griess zucker puderzucker vanillezucker backpulver natron vanille kuvertuere backzutat staerke
            schokotropfen streusel semmelbroesel paniermehl gelatine sahnesteif puddingpulver agavendicksaft marzipan'],
        'vorrat' => ['Nudeln, Reis & Konserven', '🍝', 'nudel spaghetti penne fusilli farfalle makkaroni pasta lasagne lasagneplatte reis risotto
            basmati couscous bulgur quinoa linse bohne kidneybohne kichererbse mais dose konserve dosentomate passata tomatenmark
            gewuerzgurke essiggurke olive sauerkraut rotkohl thunfisch sardelle sardine makrele suppe bruehe kokosmilch semmelwuerfel apfelmus quetschie
            sauce sosse ketchup mayonnaise mayo senf pesto oel olivenoel essig balsamico gewuerz salz pfeffer paprikapulver currypulver curry zimt oregano
            thymian kuemmel sojasauce dressing meerrettich chia leinsamen tahin taco cornichon pueree'],
        'suesses' => ['Süßes & Snacks', '🍫', 'schokolade schoko keks cookie waffel reiswaffel maiswaffel flips riegel gummibaerchen haribo bonbon lutscher
            kaugummi suessigkeit praline chip kartoffelchip fruchtchip kartoffelsnack salzstange brezelchen cracker popcorn nuss nuesse nussmix mandel cashew pistazie
            studentenfutter rosine dattel sonnenblumenkern kuerbiskern trockenfrucht snack lebkuchen spekulatius'],
        'getraenke' => ['Getränke', '🧃', 'wasser mineralwasser sprudel saft schorle apfelschorle limo limonade cola fanta sprite spezi eistee bier radler
            wein sekt prosecco sirup getraenk smoothie energydrink aperol'],
        'drogerie' => ['Drogerie & Baby', '🧴', 'drogerie windel pampers babymilch babybrei feuchttuch feuchttuecher taschentuch taschentuecher tempo shampoo duschgel
            seife handseife zahnpasta zahnbuerste zahncreme zahnseide creme sonnencreme deo rasierer rasierschaum bodylotion haarspray haargel rasierklinge watte wattepad wattestaebchen binde tampon
            slipeinlage pflaster schaumbad badeschaum'],
        'haushalt' => ['Haushalt', '🧻', 'klopapier toilettenpapier kuechenrolle kuechenpapier serviette backpapier alufolie frischhaltefolie folie
            muellbeutel muellsack gefrierbeutel spuelmittel spuelmaschine spuelmaschinentab spuelmaschinensalz klarspueler spueltab waschmittel weichspueler
            putzmittel reiniger entkalker schwamm schwammtuch schwammtuecher reinigungstuch reinigungstuecher muelltuete kerze batterie gluehbirne lappen putzlappen grillkohle zitronensaeure katzenfutter hundefutter katzenstreu katze hund blume geschenkpapier'],
        self::OTHER => ['Sonstiges', '🛒', ''],
        self::FROZEN => ['Tiefkühl', '🧊', 'eis speiseeis pizza piccolini pommes krokette fischstaebchen kartoffelpuffer reibekuchen roesti eiswuerfel
            rahmspinat blattspinat erbse eiscreme'],
    ];

    /** Steht für eine Geschmacksrichtung, wenn noch etwas anderes dabeisteht (Obst und Gemüse zählen immer so). */
    private const FLAVOURS = ['schoko', 'schokolade', 'vanille', 'nuss', 'kakao', 'honig', 'kraeuter', 'kaffee', 'zimt', 'natur'];

    /** Mehrere Wörter, die nur zusammen einen Sinn ergeben. */
    private const PHRASES = [
        '/\bgruene bohnen?\b|\bbuschbohnen?\b|\brote bete\b|\bgelbe rueben?\b|\bfrischer mais\b/' => 'obst',
        '/\bkaffee ?bohnen?\b|\bkaffee ?pads?\b/' => 'fruehstueck',
        '/\btomaten? (mark|stuecke|passiert|passata)|\b(passierte|gehackte|geschaelte|stueckige) tomaten?\b/' => 'vorrat',
        '/\bh ?milch\b/' => 'milch',
        '/\bmilch ?reis\b/' => 'milch',
        '/\bcr(e|em|eme) fraiche\b/' => 'milch',
        '/\bfeuchtes toilettenpapier\b/' => 'haushalt',
        '/\bwc\b/' => 'haushalt',
    ];

    /** @var array<string,string>|null Stichwort => Schlüssel der Abteilung */
    private static ?array $index = null;

    /** @return array{rank:int,name:string,icon:string} Abteilung zu einem Eintrag, rank = Platz im Laufweg */
    public static function of(string $title): array
    {
        $key = self::find($title);
        return ['rank' => (int) array_search($key, array_keys(self::AISLES), true), 'name' => self::AISLES[$key][0], 'icon' => self::AISLES[$key][1]];
    }

    private static function find(string $title): string
    {
        $text = strtr(mb_strtolower($title), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'î' => 'i']);
        $text = trim((string) preg_replace('/[^a-z0-9\/,(]+/', ' ', $text));
        if (preg_match('/\btk\b|tiefkuehl|tiefgekuehlt|tiefgefroren|\bgefroren/', $text)) {
            return self::FROZEN;
        }
        foreach (self::PHRASES as $pattern => $key) {
            if (preg_match($pattern, $text)) {
                return $key;
            }
        }
        // „Käse für die Pizza“, „Salat (für Oma)“: nur was davor steht; bei „Salat / Spinat“ zählt das Erste
        $head = preg_split('/\s(?:fuer|mit|ohne|zum|zur|aus|von|in)\s|[\/,(]/', $text)[0];
        return self::match($head) ?? self::match($text) ?? self::OTHER;
    }

    private static function match(string $text): ?string
    {
        $flavour = null;
        foreach (array_reverse(preg_split('/[^a-z]+/', $text, -1, PREG_SPLIT_NO_EMPTY)) as $word) {
            $hit = self::word($word);
            if ($hit === null) {
                continue;
            }
            [$keyword, $key] = $hit;
            if ($key !== 'obst' && !in_array($keyword, self::FLAVOURS, true)) {
                return $key;
            }
            $flavour ??= $key;
        }
        return $flavour;
    }

    /** @return array{0:string,1:string}|null [Stichwort, Abteilung] */
    private static function word(string $word): ?array
    {
        $best = null;
        $score = [0, 0];
        foreach (self::index() as $keyword => $key) {
            $length = strlen($keyword);
            if (preg_match("/$keyword(e|n|en|er|s|es)?$/", $word)) {
                // „ei“ nur als eigenes Wort oder in „Eier“, sonst wäre jede „Bäckerei“ ein Ei
                if ($length < 3 && !preg_match("/^{$keyword}(er)?$|{$keyword}er$/", $word)) {
                    continue;
                }
                $end = strlen($word);
            } elseif ($length >= 3 && str_starts_with($word, $keyword)) {
                $end = $length;
            } elseif ($length >= 5 && ($at = strrpos($word, $keyword)) !== false) {
                $end = $at + $length;
            } else {
                continue;
            }
            if ([$end, $length] > $score) {
                $score = [$end, $length];
                $best = [$keyword, $key];
            }
        }
        return $best;
    }

    /** @return array<string,string> */
    private static function index(): array
    {
        if (self::$index === null) {
            self::$index = [];
            foreach (self::AISLES as $key => [, , $words]) {
                foreach (preg_split('/\s+/', $words, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    self::$index[$word] = $key;
                }
            }
        }
        return self::$index;
    }
}
