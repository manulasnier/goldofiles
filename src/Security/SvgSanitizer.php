<?php

namespace Goldofiles\Security;

use DOMAttr;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMEntityReference;
use DOMNode;
use DOMProcessingInstruction;

/**
 * Assainissement des fichiers SVG.
 *
 * Un SVG n'est pas une image, c'est un document XML qui exécute du JavaScript
 * sur le domaine qui le sert. C'est la faille laissée ouverte dans KCFinder,
 * où l'extension était conservée pour raison métier sans traitement.
 *
 * La stratégie est une **liste blanche** d'éléments et d'attributs, pas une
 * liste noire. Une liste noire de balises dangereuses est toujours en retard :
 * elle suppose qu'on connaît déjà tout ce qui peut nuire. La liste blanche
 * inverse la charge — ce qui n'est pas explicitement reconnu disparaît, et un
 * vecteur inconnu tombe avec.
 *
 * Ce qui est retiré, et pourquoi :
 *
 * - `script`, gestionnaires `on*` — exécution directe.
 * - `foreignObject` — porte d'entrée vers du HTML arbitraire dans le SVG.
 * - `animate`, `set`, `animateTransform` — SMIL sait écrire dans un attribut,
 *   `<set attributeName="href" to="javascript:…">` contourne toute validation
 *   faite sur la valeur initiale de l'attribut.
 * - Références externes (`use`, `image`, `filter`) — fuite de données par
 *   requête sortante, et chargement de contenu non contrôlé.
 * - `DOCTYPE` avec entités — XXE et expansion d'entités (« billion laughs »).
 */
final class SvgSanitizer
{
    /**
     * Éléments conservés. Tout le reste est supprimé avec son sous-arbre.
     *
     * @var list<string>
     */
    private const ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'switch',
        'title', 'desc', 'metadata',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath',
        'image',
        'lineargradient', 'radialgradient', 'stop', 'pattern',
        'clippath', 'mask', 'marker', 'style', 'a',
        'filter',
        'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite',
        'feconvolvematrix', 'fediffuselighting', 'fedisplacementmap',
        'fedropshadow', 'feflood', 'fefunca', 'fefuncb', 'fefuncg', 'fefuncr',
        'fegaussianblur', 'femerge', 'femergenode', 'femorphology', 'feoffset',
        'fespecularlighting', 'fetile', 'feturbulence',
    ];

    /**
     * Attributs conservés, comparés sur le nom local (sans préfixe).
     *
     * @var list<string>
     */
    private const ALLOWED_ATTRIBUTES = [
        'id', 'class', 'style', 'transform', 'version', 'viewbox',
        'width', 'height', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry',
        'd', 'points', 'pathlength', 'dx', 'dy', 'rotate', 'textlength', 'lengthadjust',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity',
        'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray',
        'stroke-dashoffset', 'opacity', 'color', 'display', 'visibility', 'overflow',
        'font-family', 'font-size', 'font-style', 'font-weight', 'font-variant',
        'text-anchor', 'text-decoration', 'letter-spacing', 'word-spacing',
        'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'writing-mode',
        'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform',
        'spreadmethod', 'fx', 'fy',
        'patternunits', 'patterncontenttunits', 'patterncontentunits', 'patterntransform',
        'clip-path', 'clip-rule', 'clippathunits', 'mask', 'maskunits', 'maskcontentunits',
        'marker-start', 'marker-mid', 'marker-end', 'markerwidth', 'markerheight',
        'markerunits', 'orient', 'refx', 'refy',
        'filter', 'filterunits', 'primitiveunits', 'result', 'in', 'in2',
        'stddeviation', 'flood-color', 'flood-opacity', 'values', 'type', 'mode',
        'operator', 'k1', 'k2', 'k3', 'k4', 'radius', 'tablevalues', 'slope', 'intercept',
        'amplitude', 'exponent', 'basefrequency', 'numoctaves', 'seed', 'stitchtiles',
        'preserveaspectratio', 'shape-rendering', 'image-rendering', 'color-interpolation',
        'color-interpolation-filters', 'vector-effect', 'paint-order', 'mix-blend-mode',
        'isolation', 'href', 'space',
    ];

    /**
     * Attributs porteurs d'une référence, dont la valeur est validée à part.
     *
     * @var list<string>
     */
    private const REFERENCE_ATTRIBUTES = ['href', 'fill', 'stroke', 'clip-path', 'mask', 'filter',
        'marker-start', 'marker-mid', 'marker-end'];

    /**
     * Assainit un document SVG.
     *
     * @param string $svg Contenu brut du fichier.
     * @return string Contenu assaini, prêt à être écrit.
     * @throws UnsafeFileException Si le contenu n'est pas un SVG exploitable ou
     *                             contient une construction irrécupérable.
     */
    public function sanitize(string $svg): string
    {
        $this->assertNoEntities($svg);

        $document = new DOMDocument();
        $document->preserveWhiteSpace = false;
        $document->formatOutput = false;

        // LIBXML_NONET coupe tout accès réseau pendant l'analyse. LIBXML_NOENT
        // n'est volontairement PAS passé : ce drapeau *active* la substitution
        // d'entités, c'est-à-dire exactement ce contre quoi on se protège — son
        // nom prête à confusion.
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || $document->documentElement === null) {
            throw new UnsafeFileException('Fichier SVG illisible : XML invalide.');
        }

        if (strtolower($document->documentElement->localName) !== 'svg') {
            throw new UnsafeFileException('Fichier SVG invalide : la racine n\'est pas <svg>.');
        }

        $this->assertNoDoctypeSubset($document);
        $this->assertNoEntityReferences($document->documentElement);

        $this->stripDocumentLevel($document);
        $this->clean($document->documentElement);

        $output = $document->saveXML();

        if ($output === false) {
            throw new UnsafeFileException('Sérialisation du SVG assaini impossible.');
        }

        return $output;
    }

    /**
     * Refuse un document déclarant des entités, avant toute analyse.
     *
     * Le contrôle porte sur **tout** le fichier, pas sur ses premiers octets.
     * Une première version ne regardait que les 4 Ko de tête, en supposant
     * qu'une déclaration d'entité s'y trouvait forcément. C'est faux : la
     * grammaire XML autorise des commentaires avant le DOCTYPE, et 5 Ko de
     * bourrage en commentaire suffisaient à repousser le `<!ENTITY` hors de la
     * fenêtre observée.
     *
     * Le risque de faux positif est théorique : dans un XML valide, le littéral
     * `<!ENTITY` ne peut apparaître ailleurs que dans une déclaration, une
     * section CDATA ou un commentaire — jamais dans un SVG produit par un
     * logiciel de dessin. Et le pire cas reste un dépôt refusé avec un message
     * clair, pas une faille.
     *
     * @throws UnsafeFileException
     */
    private function assertNoEntities(string $svg): void
    {
        if (stripos($svg, '<!ENTITY') !== false) {
            throw new UnsafeFileException('Fichier SVG refusé : déclaration d\'entité.');
        }
    }

    /**
     * Contrôle structurel après analyse, en second verrou.
     *
     * Le contrôle sur la chaîne brute reste une heuristique : il travaille sur
     * du texte, pas sur la grammaire. Celui-ci interroge l'arbre produit par
     * l'analyseur, qui a fait le travail correctement — un sous-ensemble
     * interne de DTD n'a aucun usage légitime dans une image.
     *
     * @throws UnsafeFileException
     */
    private function assertNoDoctypeSubset(DOMDocument $document): void
    {
        $doctype = $document->doctype;

        if ($doctype === null) {
            return;
        }

        // Seul le sous-ensemble interne est rédhibitoire, car c'est lui qui
        // porte les déclarations d'entités. Un identifiant public ou système
        // — « <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "…svg11.dtd"> » —
        // est laissé passer : c'est l'en-tête que produisent Illustrator et les
        // exports SVG 1.1, il figure dans une grande partie des fichiers réels,
        // aucune DTD externe n'est chargée (chargement d'entités externes
        // désactivé par défaut, doublé de LIBXML_NONET), et la déclaration est
        // de toute façon retirée à la sérialisation par stripDocumentLevel().
        if (
            trim((string) $doctype->internalSubset) !== ''
            || $doctype->entities->length > 0
        ) {
            throw new UnsafeFileException('Fichier SVG refusé : sous-ensemble de DTD interne.');
        }
    }

    /**
     * Refuse un document contenant des références d'entité non résolues.
     *
     * PHP ne substitue pas les entités par défaut : elles restent dans l'arbre
     * sous forme de nœuds DOMEntityReference. Les laisser passer produirait un
     * fichier assaini référençant une entité qui n'est plus déclarée — invalide
     * au mieux, réinterprété au pire par un consommateur plus permissif.
     *
     * @throws UnsafeFileException
     */
    private function assertNoEntityReferences(DOMNode $node): void
    {
        if ($node instanceof DOMEntityReference) {
            throw new UnsafeFileException('Fichier SVG refusé : référence d\'entité.');
        }

        if ($node instanceof DOMElement) {
            foreach ($node->attributes as $attribute) {
                $this->assertNoEntityReferences($attribute);
            }
        }

        foreach ($node->childNodes as $child) {
            $this->assertNoEntityReferences($child);
        }
    }

    /**
     * Retire tout ce qui se trouve au niveau document, à côté de l'élément
     * racine : DOCTYPE, commentaires, et surtout instructions de traitement.
     *
     * Ce nettoyage est distinct du parcours récursif parce que ces nœuds ne
     * sont enfants d'aucun élément — ils sont frères de la racine. Un
     * `<?xml-stylesheet href="…"?>` placé là échappe à clean() et reste une
     * requête sortante, doublée d'une exécution XSLT côté navigateur.
     */
    private function stripDocumentLevel(DOMDocument $document): void
    {
        foreach (iterator_to_array($document->childNodes) as $node) {
            if ($node !== $document->documentElement) {
                $document->removeChild($node);
            }
        }
    }

    /**
     * Parcourt récursivement l'arbre et supprime tout ce qui n'est pas reconnu.
     *
     * Le parcours des enfants se fait sur une copie de la liste : DOMNodeList
     * est vivante, supprimer pendant l'itération ferait sauter des nœuds.
     */
    private function clean(DOMElement $element): void
    {
        $this->cleanAttributes($element);

        $children = iterator_to_array($element->childNodes);

        foreach ($children as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $element->removeChild($child);

                continue;
            }

            if (!$child instanceof DOMElement) {
                continue;
            }

            if (!in_array(strtolower($child->localName), self::ALLOWED_ELEMENTS, true)) {
                $element->removeChild($child);

                continue;
            }

            if (strtolower($child->localName) === 'style') {
                $child->textContent = $this->cleanCss($child->textContent);

                continue;
            }

            $this->clean($child);
        }
    }

    /**
     * Filtre les attributs d'un élément.
     */
    private function cleanAttributes(DOMElement $element): void
    {
        /** @var list<DOMAttr> $attributes */
        $attributes = iterator_to_array($element->attributes);

        foreach ($attributes as $attribute) {
            $name = strtolower($attribute->localName);
            $full = strtolower($attribute->nodeName);

            // Les déclarations de namespace sont conservées telles quelles :
            // les retirer casserait le rendu du document.
            if ($full === 'xmlns' || str_starts_with($full, 'xmlns:')) {
                continue;
            }

            if (str_starts_with($name, 'on')) {
                $element->removeAttributeNode($attribute);

                continue;
            }

            if (!in_array($name, self::ALLOWED_ATTRIBUTES, true)) {
                $element->removeAttributeNode($attribute);

                continue;
            }

            if ($name === 'style') {
                $attribute->value = $this->cleanCss($attribute->value);

                continue;
            }

            if (
                in_array($name, self::REFERENCE_ATTRIBUTES, true)
                && !$this->isSafeReference($attribute->value, strtolower($element->localName))
            ) {
                $element->removeAttributeNode($attribute);
            }
        }
    }

    /**
     * La valeur d'un attribut de référence est-elle acceptable ?
     *
     * Sont acceptés : une référence interne au document (« #id »), une image
     * embarquée en data: URI, une couleur ou un mot-clé ordinaire. Sont
     * refusées les URL sortantes — sauf sur un élément `a`, où le lien externe
     * est l'usage même de l'élément.
     */
    private function isSafeReference(string $value, string $elementName): bool
    {
        $value = trim($value);

        if ($value === '' || str_starts_with($value, '#')) {
            return true;
        }

        // « url(#id) » interne : le seul usage légitime de url() ici.
        if (preg_match('/^url\(\s*[\'"]?#/i', $value) === 1) {
            return true;
        }

        // Une valeur sans « : » ni « url( » est une couleur ou un mot-clé
        // (« none », « currentColor », « #fff », « rgb(0 0 0) ») : sans danger.
        if (!str_contains($value, ':') && stripos($value, 'url(') === false) {
            return true;
        }

        if (preg_match('#^data:image/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=\s]+$#i', $value) === 1) {
            return true;
        }

        if ($elementName === 'a' && preg_match('#^https?://#i', $value) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Neutralise le CSS d'un attribut `style` ou d'un élément `<style>`.
     *
     * Les `url()` externes sont remplacés par `none` plutôt que supprimés :
     * une propriété privée de sa valeur produit une déclaration invalide qui
     * peut faire tomber tout le bloc.
     */
    private function cleanCss(string $css): string
    {
        $css = (string) preg_replace('/@import[^;]*;?/i', '', $css);
        $css = (string) preg_replace('/expression\s*\(/i', 'void(', $css);
        $css = (string) preg_replace('/behavior\s*:[^;]*;?/i', '', $css);

        return (string) preg_replace_callback(
            '/url\(\s*[\'"]?([^\'")]*)[\'"]?\s*\)/i',
            static function (array $matches): string {
                $target = trim($matches[1]);

                $safe = str_starts_with($target, '#')
                    || preg_match('#^data:image/(png|jpeg|gif|webp);base64,#i', $target) === 1;

                return $safe ? $matches[0] : 'none';
            },
            $css
        );
    }
}
