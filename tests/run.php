<?php
/**
 * Dependency-free tests for the models and the HTTP pages.
 *
 * Usage: php tests/run.php
 * Needs a disposable database freshly loaded from database_schema.sql,
 * reachable through the HOTEL_DB_* environment variables.
 */

require_once __DIR__ . '/../Security.php';
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../Chambre.php';
require_once __DIR__ . '/../Client.php';
require_once __DIR__ . '/../Reservation.php';

$failures = 0;

function check(string $label, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

function value(PDO $db, string $sql, array $params = [])
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

$db = (new Database())->getConnection();
if (!$db) {
    fwrite(STDERR, "No database connection.\n");
    exit(1);
}

echo "Security helpers\n";
$_SESSION = [];
$token = csrf_token();
check('token is stable within a session', $token === csrf_token());
check('matching token is accepted', csrf_is_valid($token));
check('wrong, missing and array tokens are rejected', !csrf_is_valid('nope') && !csrf_is_valid(null) && !csrf_is_valid([$token]));
check('e() escapes markup', e('<b>"x"</b>') === '&lt;b&gt;&quot;x&quot;&lt;/b&gt;');
check('e() keeps rows that were stored escaped readable', e('L&#039;Alami') === 'L&#039;Alami');

echo "Clients\n";
$client = new Client($db);
$client->nom_complet = "Sara L'Idrissi";
$client->cin = 'TEST001';
$client->telephone = '0600000001';
$client->email = 'sara@example.com';
check('create', $client->create());
$id_client = (int) value($db, "SELECT id_client FROM clients WHERE cin = 'TEST001'");
check('name is stored unescaped', value($db, 'SELECT nom_complet FROM clients WHERE id_client = ?', [$id_client]) === "Sara L'Idrissi");
check('duplicate CIN is refused without an exception', $client->create() === false);
$client->id_client = $id_client;
$client->telephone = '0600000002';
check('update', $client->update());
check('update is saved', value($db, 'SELECT telephone FROM clients WHERE id_client = ?', [$id_client]) === '0600000002');

echo "Rooms and reservations\n";
$chambre = new Chambre($db);
$chambre->numero_chambre = 'T1';
$chambre->type_chambre = 'Double';
$chambre->prix_nuit = '500';
$chambre->statut = 'Disponible';
check('room create', $chambre->create());
check('duplicate room number is refused without an exception', $chambre->create() === false);
$id_chambre = (int) value($db, "SELECT id_chambre FROM chambres WHERE numero_chambre = 'T1'");

function reserver(PDO $db, int $client, int $chambre, string $du, string $au): bool
{
    $reservation = new Reservation($db);
    $reservation->id_client = $client;
    $reservation->id_chambre = $chambre;
    $reservation->date_arrivee = $du;
    $reservation->date_depart = $au;
    return $reservation->create();
}

$today = date('Y-m-d');
$from = date('Y-m-d', strtotime('-3 days'));
check('reservation create', reserver($db, $id_client, $id_chambre, $from, $today));
$id_res = (int) value($db, 'SELECT MAX(id_reservation) FROM reservations WHERE id_chambre = ?', [$id_chambre]);
check('amount is nights x rate', (float) value($db, 'SELECT montant_total FROM reservations WHERE id_reservation = ?', [$id_res]) === 1500.0);
check('overlapping stay is refused', !reserver($db, $id_client, $id_chambre, date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('+1 day'))));
check('departure before arrival is refused', !reserver($db, $id_client, $id_chambre, $today, $from));
check('unknown status is refused', !(new Reservation($db))->updateStatut($id_res, 'Piratée'));

echo "HTTP\n";
$port = 8099;
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__)], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($server) {
    proc_terminate($server);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

$jar = tempnam(sys_get_temp_dir(), 'jar');
function http(string $path, ?array $post = null): array
{
    global $port, $jar;
    $ch = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIELIST => 'RELOAD']);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    $result = [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
    unset($ch); // flushes the cookie jar
    return $result;
}
function token_in(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $html, $m) ? $m[1] : '';
}

$password = bin2hex(random_bytes(8));
$db->prepare("UPDATE utilisateurs SET password = ? WHERE username = 'admin'")->execute([password_hash($password, PASSWORD_DEFAULT)]);

check('dashboard redirects guests to the login page', str_ends_with(http('index.php')[2], 'login.php'));
check('login without a token is refused', http('login.php', ['username' => 'admin', 'password' => $password])[0] === 403);
$login = token_in(http('login.php')[1]);
check('login with a token works', str_ends_with(http('login.php', ['csrf_token' => $login, 'username' => 'admin', 'password' => $password])[2], 'index.php'));

[$code, $dashboard] = http('index.php');
$token = token_in($dashboard);
check('dashboard lists the departure of the day', $code === 200 && str_contains($dashboard, 'Sara L&#039;Idrissi') && $token !== '');
foreach (['chambres', 'clients', 'reservations'] as $page) {
    [$code, $html] = http("pages/$page.php?statut=" . urlencode('<script>alert(1)</script>'));
    check("$page page renders without warnings or reflected markup", $code === 200 && !str_contains($html, '<script>alert(1)') && !preg_match('/(Warning|Notice|Deprecated|Fatal error):/', strip_tags($html)));
}

[$code, $html] = http('pages/clients.php', ['csrf_token' => $token, 'modifier_client' => '1', 'id_client' => $id_client, 'nom_complet' => 'Sara Idrissi', 'cin' => 'TEST001', 'telephone' => '0600000003', 'email' => '']);
check('editing a client from the page works', $code === 200 && value($db, 'SELECT telephone FROM clients WHERE id_client = ?', [$id_client]) === '0600000003');

http("index.php?action=checkout&id_res=$id_res&id_ch=$id_chambre");
check('a GET link can no longer check a guest out', value($db, 'SELECT statut_reservation FROM reservations WHERE id_reservation = ?', [$id_res]) === 'Confirmée');
check('check-out without a token is refused', http('index.php', ['checkout' => '1', 'id_reservation' => $id_res])[0] === 403);
check('check-out with a token succeeds', str_contains(http('index.php', ['csrf_token' => $token, 'checkout' => '1', 'id_reservation' => $id_res])[2], 'status=success'));
check('stay is closed and the room is free', value($db, 'SELECT statut_reservation FROM reservations WHERE id_reservation = ?', [$id_res]) === 'Terminée'
    && value($db, 'SELECT statut FROM chambres WHERE id_chambre = ?', [$id_chambre]) === 'Disponible');
check('a second check-out is refused', str_contains(http('index.php', ['csrf_token' => $token, 'checkout' => '1', 'id_reservation' => $id_res])[2], 'status=error'));
check('invoice renders', str_contains(http("pages/facture.php?id=$id_res")[1], 'FACTURE'));

echo $failures === 0 ? "\nAll tests passed.\n" : "\n$failures test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
