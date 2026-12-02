<?php

use Goldofiles\Files\InvalidPathException;
use Goldofiles\Http\ExceptionHandler;
use Goldofiles\Http\Feedback;
use Goldofiles\Http\HttpException;
use Goldofiles\Http\Request;
use Goldofiles\Http\Response;
use Goldofiles\Logger;
use Goldofiles\Security\UnsafeFileException;
use Goldofiles\Security\ValidationException;
use Goldofiles\Storage\StorageException;

groupe('Response — enveloppe');

test('le succès porte toujours un feedback affichable', static function (): void {
    $reponse = Response::ok(['fichiers' => []], Feedback::success('Dossier créé.'));
    $charge = json_decode($reponse->body(), true);

    estIdentique(true, $charge['ok']);
    estIdentique('success', $charge['feedback']['level']);
    estIdentique('Dossier créé.', $charge['feedback']['message']);
});

test('l\'échec porte un feedback de même forme', static function (): void {
    $reponse = Response::failure(HttpException::conflict('Un fichier porte déjà ce nom.'));
    $charge = json_decode($reponse->body(), true);

    estIdentique(409, $reponse->status());
    estIdentique(false, $charge['ok']);
    estIdentique('error', $charge['feedback']['level']);
    estIdentique('Un fichier porte déjà ce nom.', $charge['feedback']['message']);
});

groupe('Response — en-têtes de sécurité');

test('les fichiers servis ne peuvent pas s\'exécuter', static function (): void {
    $entetes = Response::file('<svg/>', 'image/svg+xml', 'icone.svg', true)->headers();

    estIdentique('nosniff', $entetes['X-Content-Type-Options']);
    estIdentique("default-src 'none'; sandbox", $entetes['Content-Security-Policy']);
    estIdentique('image/svg+xml', $entetes['Content-Type']);
});

test('le nom de fichier est transmis sous ses deux formes', static function (): void {
    $entetes = Response::file('x', 'image/png', 'Été à la mer.png')->headers();

    estVrai(str_contains($entetes['Content-Disposition'], 'attachment;'), 'téléchargement forcé');
    estVrai(str_contains($entetes['Content-Disposition'], 'filename*=UTF-8'), 'forme UTF-8 présente');
    estVrai(
        !preg_match('/filename="[^"]*[\x80-\xFF]/', $entetes['Content-Disposition']),
        'la forme ASCII ne contient pas d\'octet haut'
    );
});

test('la page autorise l\'iframe CKEditor mais pas le script en ligne', static function (): void {
    $csp = Response::html('<p>x</p>')->headers()['Content-Security-Policy'];

    // CKEditor affiche la médiathèque dans une iframe du même domaine :
    // X-Frame-Options: DENY casserait l'usage principal du composant.
    estVrai(str_contains($csp, "frame-ancestors 'self'"), 'iframe autorisée : ' . $csp);
    estVrai(!str_contains($csp, 'unsafe-inline'), 'aucun unsafe-inline : ' . $csp);
    estVrai(str_contains($csp, "nonce-" . Response::nonce()), 'nonce présent');
});

test('l\'encodage pour HTML neutralise la fermeture de balise', static function (): void {
    // Sans les drapeaux HEX_*, cette valeur ferme le <script> et tout ce qui
    // suit devient du HTML exécuté. Correctif qui avait dû être appliqué à la
    // main sur tpl/tpl_javascript.php dans KCFinder.
    $encode = Response::jsonForHtml(['nom' => '</script><img src=x onerror=alert(1)>']);

    neContientPas($encode, ['</script>', '<img']);
});

groupe('Request');

test('refuse un paramètre transmis en tableau là où une chaîne est attendue', static function (): void {
    $requete = new Request('GET', ['path' => ['a', 'b']]);

    estIdentique('', $requete->string('path'), 'valeur par défaut retournée');
});

test('traduit un chemin refusé en erreur affichable', static function (): void {
    $requete = new Request('GET', ['path' => 'photos/../../etc']);

    $e = leve(HttpException::class, static fn () => $requete->path());

    estIdentique(400, $e->status());
    estIdentique('Chemin invalide.', $e->feedback()->message);
    estVrai($e->getMessage() !== $e->feedback()->message, 'le journal reçoit un message distinct');
});

groupe('ExceptionHandler — cloisonnement des messages');

test('une non-conformité est expliquée à l\'utilisateur', static function (): void {
    $handler = new ExceptionHandler(new Logger(static function (): void {
        throw new Exception('aucune journalisation attendue');
    }));

    $e = $handler->toHttpException(new ValidationException('Fichier trop volumineux : 12 Mo pour un maximum de 10 Mo.'));

    estIdentique(400, $e->status());
    estIdentique('Fichier trop volumineux : 12 Mo pour un maximum de 10 Mo.', $e->feedback()->message);
});

test('un refus de sécurité est journalisé mais reste muet à l\'écran', static function (): void {
    $journal = [];
    $handler = new ExceptionHandler(new Logger(static function (string $niveau, string $message) use (&$journal): void {
        $journal[] = [$niveau, $message];
    }));

    $e = $handler->toHttpException(new UnsafeFileException('Contenu dangereux sous l\'extension « jpg ».'));

    estIdentique('Ce fichier a été refusé.', $e->feedback()->message);
    estIdentique('security', $journal[0][0]);
    estVrai(str_contains($journal[0][1], 'dangereux'), 'le détail part au journal');
});

test('une erreur de stockage ne révèle aucun chemin serveur', static function (): void {
    $journal = [];
    $handler = new ExceptionHandler(new Logger(static function (string $niveau, string $message) use (&$journal): void {
        $journal[] = [$niveau, $message];
    }));

    $e = $handler->toHttpException(new StorageException('Écriture impossible : /var/www/vhosts/site/public/x.jpg'));

    estIdentique(500, $e->status());
    neContientPas($e->feedback()->message, ['/var/www', '.jpg'], 'aucun chemin à l\'écran');
    estVrai(str_contains($journal[0][1], '/var/www'), 'le chemin part au journal');
});

test('une exception inattendue ne fuit pas son message', static function (): void {
    $handler = new ExceptionHandler(new Logger(static fn (): null => null));

    $e = $handler->toHttpException(new RuntimeException('SQLSTATE[28000] mot de passe refusé pour root@localhost'));

    estIdentique(500, $e->status());
    neContientPas($e->feedback()->message, ['SQLSTATE', 'root@localhost']);
});

test('un chemin refusé est traité comme un événement de sécurité', static function (): void {
    $journal = [];
    $handler = new ExceptionHandler(new Logger(static function (string $niveau) use (&$journal): void {
        $journal[] = $niveau;
    }));

    $handler->toHttpException(new InvalidPathException('Remontée de dossier refusée.'));

    estIdentique('security', $journal[0]);
});
