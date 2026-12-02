<?php

use Goldofiles\Security\SvgSanitizer;
use Goldofiles\Security\UnsafeFileException;

groupe('SvgSanitizer — exécution de code');

$sanitizer = new SvgSanitizer();

/** Motifs qui ne doivent jamais subsister dans une sortie assainie. */
$interdits = ['script', 'javascript:', 'evil.tld', 'foreignObject', '@import', 'onload', 'onclick'];

test('retire les éléments et attributs exécutables', static function () use ($sanitizer, $interdits): void {
    $cas = [
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="5" height="5"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><circle r="5"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><rect onclick="alert(1)" width="5" height="5"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><a href="javascript:alert(1)"><text>clic</text></a></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><handler type="text/javascript">alert(1)</handler></svg>',
    ];

    foreach ($cas as $svg) {
        neContientPas($sanitizer->sanitize($svg), $interdits);
    }
});

test('retire foreignObject et son sous-arbre', static function () use ($sanitizer, $interdits): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject>'
        . '<body xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></body></foreignObject></svg>';

    neContientPas($sanitizer->sanitize($svg), $interdits);
});

test('retire l\'animation SMIL, qui sait réécrire un attribut validé', static function () use ($sanitizer): void {
    // <set attributeName="href" to="javascript:…"> contourne toute validation
    // portant sur la valeur initiale de l'attribut.
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><a><set attributeName="href" to="javascript:alert(1)"/>'
        . '<text>x</text></a></svg>';

    neContientPas($sanitizer->sanitize($svg), ['<set', 'javascript:']);
});

groupe('SvgSanitizer — requêtes sortantes');

test('retire les références externes', static function () use ($sanitizer, $interdits): void {
    $cas = [
        '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'
            . '<use xlink:href="https://evil.tld/p.svg#x"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://evil.tld/pixel.png" width="1" height="1"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><style>@import url("https://evil.tld/x.css");</style></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><rect style="fill:url(https://evil.tld/a)" width="5" height="5"/></svg>',
    ];

    foreach ($cas as $svg) {
        neContientPas($sanitizer->sanitize($svg), $interdits);
    }
});

test('retire les instructions de traitement au niveau document', static function () use ($sanitizer): void {
    /*
     * Régression : clean() part de l'élément racine et ne voit jamais ses
     * frères. Une instruction xml-stylesheet y survivait, avec exécution XSLT
     * à la clé. Commentaire de bloc volontaire : dans un commentaire « // »,
     * la séquence de fermeture PHP couperait le fichier.
     */
    $svg = '<?xml version="1.0"?><?xml-stylesheet href="https://evil.tld/x.xsl" type="text/xsl"?>'
        . '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';

    neContientPas($sanitizer->sanitize($svg), ['evil.tld', 'xml-stylesheet']);
});

groupe('SvgSanitizer — entités XML');

test('refuse les déclarations d\'entité', static function () use ($sanitizer): void {
    $xxe = '<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
        . '<svg xmlns="http://www.w3.org/2000/svg"><text>&xxe;</text></svg>';

    leve(UnsafeFileException::class, static fn () => $sanitizer->sanitize($xxe));
});

test('refuse une entité repoussée hors des premiers octets', static function () use ($sanitizer): void {
    // Régression : le contrôle ne portait que sur les 4 Ko de tête. La
    // grammaire XML autorise des commentaires avant le DOCTYPE, et 5 Ko de
    // bourrage suffisaient à faire passer la déclaration.
    $bourrage = '<!--' . str_repeat('A', 5000) . '-->';
    $svg = '<?xml version="1.0"?>' . $bourrage
        . '<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
        . '<svg xmlns="http://www.w3.org/2000/svg"><text>&xxe;</text></svg>';

    leve(UnsafeFileException::class, static fn () => $sanitizer->sanitize($svg));
});

groupe('SvgSanitizer — fichiers légitimes');

test('accepte un SVG de logiciel de dessin sans l\'abîmer', static function () use ($sanitizer): void {
    $svg = '<?xml version="1.0" encoding="UTF-8"?><!-- Generator: Inkscape -->'
        . '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">'
        . '<title>Pictogramme</title><defs><linearGradient id="g1"><stop offset="0" stop-color="#fff"/>'
        . '</linearGradient></defs><g id="calque1" transform="translate(2,2)">'
        . '<path d="M4 4h16v16H4z" fill="url(#g1)" stroke="#464d5d" stroke-width="1.5"/></g></svg>';

    $sortie = $sanitizer->sanitize($svg);

    estVrai(str_contains($sortie, 'viewBox="0 0 24 24"'), 'viewBox conservé');
    estVrai(str_contains($sortie, 'M4 4h16v16H4z'), 'tracé conservé');
    estVrai(str_contains($sortie, 'url(#g1)'), 'référence interne conservée');
    estVrai(str_contains($sortie, 'translate(2,2)'), 'transformation conservée');
    estVrai(str_contains($sortie, '<title>Pictogramme</title>'), 'titre conservé');
});

test('accepte le DOCTYPE public des exports SVG 1.1', static function () use ($sanitizer): void {
    // Illustrator et les vieux exports en produisent un. Il est inoffensif —
    // aucune DTD externe n'est chargée — et il est retiré à la sérialisation.
    // Le refuser rejetterait une grande partie des SVG réels.
    $svg = '<?xml version="1.0" encoding="utf-8"?>'
        . '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">'
        . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/></svg>';

    $sortie = $sanitizer->sanitize($svg);

    estVrai(str_contains($sortie, 'M4 4h16v16H4z'), 'tracé conservé');
    neContientPas($sortie, ['DOCTYPE'], 'la déclaration est retirée');
});

test('refuse ce qui n\'est pas un SVG', static function () use ($sanitizer): void {
    leve(UnsafeFileException::class, static fn () => $sanitizer->sanitize('<html><body>x</body></html>'));
    leve(UnsafeFileException::class, static fn () => $sanitizer->sanitize('pas du xml du tout'));
});
