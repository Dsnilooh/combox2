
<?php
session_start();

if (
    !isset($_SESSION['user_id']) ||
    $_SERVER['REQUEST_METHOD'] !== 'POST'
) {
    header('Location: login.html');
    exit;
}

require __DIR__ . '/config/supabase.php';

if (!$supa_conn) {
    exit('No se pudo conectar con la base de datos.');
}

$id = $_SESSION['user_id'];

$result = pg_query_params(
    $supa_conn,
    'UPDATE public.users
     SET status = FALSE,
         delete_at = NOW(),
         update_at = NOW()
     WHERE id = $1 AND status = TRUE',
    [$id]
);

if (!$result || pg_affected_rows($result) !== 1) {
    pg_close($supa_conn);
    exit('No se pudo desactivar la cuenta.');
}

pg_close($supa_conn);

$_SESSION = [];
session_destroy();

header('Location: login.html?cuenta=desactivada');
exit;
