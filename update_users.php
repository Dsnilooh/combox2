
<?php
session_start();

// VERIFICAR SESIÓN Y MÉTODO
if (
    !isset($_SESSION['user_id']) ||
    $_SERVER['REQUEST_METHOD'] !== 'POST'
) {
    header('Location: login.html');
    exit;
}

// DATOS DEL FORMULARIO
$nombre = trim($_POST['fname'] ?? '');
$apellido = trim($_POST['lname'] ?? '');
$telefono = trim($_POST['mphone'] ?? '');
$email = trim($_POST['email'] ?? '');

if (
    $nombre === '' ||
    $apellido === '' ||
    $telefono === '' ||
    $email === '' ||
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    exit('Verifica los campos obligatorios y el correo electrónico.');
}

// CONEXIÓN
require __DIR__ . '/config/supabase.php';

if (!$supa_conn) {
    exit('No se pudo conectar con la base de datos.');
}

$id = $_SESSION['user_id'];

// CONSULTAR FOTO ACTUAL
$result = pg_query_params(
    $supa_conn,
    'SELECT photo_url FROM public.users WHERE id = $1',
    [$id]
);

$current = $result ? pg_fetch_assoc($result) : false;

if (!$current) {
    pg_close($supa_conn);
    exit('No se encontró el usuario.');
}

$oldPhoto = $current['photo_url'] ?? '';
$photoUrl = $oldPhoto ?: null;

// VALIDAR CORREO Y TELÉFONO DUPLICADOS
$duplicate = pg_query_params(
    $supa_conn,
    'SELECT id FROM public.users
     WHERE (LOWER(email) = LOWER($1) OR mobile_phone = $2)
       AND id <> $3
     LIMIT 1',
    [$email, $telefono, $id]
);

if (!$duplicate) {
    pg_close($supa_conn);
    exit('Error al verificar los datos.');
}

if (pg_num_rows($duplicate) > 0) {
    pg_close($supa_conn);
    exit('El correo o teléfono ya pertenece a otro usuario.');
}

// CARPETA COMPARTIDA, FUERA DE LOS PROYECTOS
$uploadDir = dirname(__DIR__) . '/shared_uploads/users/';
$publicPath = '/shared_uploads/users/';

// RUTA ANTIGUA DE COMBOX2
$legacyPublicPath = '/combox2/uploads/users/';

$newFile = null;
$newPhotoCreated = false;

// MIGRAR RUTA ANTIGUA SI LA FOTO YA FUE COPIADA
if (
    $oldPhoto &&
    strpos($oldPhoto, $legacyPublicPath) === 0
) {
    $oldFilename = basename($oldPhoto);
    $sharedExistingFile = $uploadDir . $oldFilename;

    if (is_file($sharedExistingFile)) {
        $photoUrl = $publicPath . $oldFilename;
    }
}

try {

    // SUBIR FOTO NUEVA SI SE SELECCIONÓ
    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException(
                'Error al cargar la fotografía. Verifica que no supere el límite permitido.'
            );
        }

        // LÍMITE DE 2 MB
        $maxSize = 2 * 1024 * 1024;

        if ($_FILES['photo']['size'] > $maxSize) {
            throw new RuntimeException(
                'La fotografía no puede superar los 2 MB.'
            );
        }

        // VALIDAR TIPO REAL DE IMAGEN
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['photo']['tmp_name']);

        $allowed = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp'
        ];

        if (!isset($allowed[$mime])) {
            throw new RuntimeException(
                'Formato no permitido. Usa JPG, JPEG, PNG, GIF o WEBP.'
            );
        }

        // CREAR CARPETA COMPARTIDA SI NO EXISTE
        if (!is_dir($uploadDir)) {
            if (!mkdir($uploadDir, 0755, true)) {
                throw new RuntimeException(
                    'No se pudo crear la carpeta compartida de fotografías.'
                );
            }
        }

        // NOMBRE ÚNICO
        $filename = 'user_' . $id . '_' .
            bin2hex(random_bytes(8)) . '.' . $allowed[$mime];

        $newFile = $uploadDir . $filename;

        // GUARDAR FOTO EN shared_uploads/users
        if (!move_uploaded_file(
            $_FILES['photo']['tmp_name'],
            $newFile
        )) {
            throw new RuntimeException(
                'No se pudo guardar la fotografía.'
            );
        }

        $newPhotoCreated = true;

        // RUTA INDEPENDIENTE DE COMBOOX Y COMBOX2
        $photoUrl = $publicPath . $filename;
    }

    // ACTUALIZAR PERFIL EN SUPABASE
    $sql = '
        UPDATE public.users
        SET firstname = $1,
            lastname = $2,
            mobile_phone = $3,
            email = $4,
            photo_url = $5,
            update_at = NOW()
        WHERE id = $6
    ';

    $updated = pg_query_params(
        $supa_conn,
        $sql,
        [
            $nombre,
            $apellido,
            $telefono,
            $email,
            $photoUrl,
            $id
        ]
    );

    if (!$updated) {
        throw new RuntimeException(
            'Error actualizando usuario: ' .
            pg_last_error($supa_conn)
        );
    }

    // ACTUALIZAR SESIÓN
    $_SESSION['user_name'] = $nombre . ' ' . $apellido;
    $_SESSION['photo_url'] = $photoUrl ?? '';

    pg_close($supa_conn);

    // ELIMINAR FOTO ANTERIOR SOLO SI ESTABA EN LA CARPETA COMPARTIDA
    if (
        $newPhotoCreated &&
        $oldPhoto &&
        strpos($oldPhoto, $publicPath) === 0
    ) {
        $oldFilename = basename($oldPhoto);
        $oldFile = $uploadDir . $oldFilename;

        if (is_file($oldFile) && $oldFile !== $newFile) {
            unlink($oldFile);
        }
    }

    // VOLVER A EDITAR PERFIL
    header('Location: edit_users.php?actualizado=ok');
    exit;

} catch (Throwable $e) {

    // ELIMINAR FOTO NUEVA SI FALLÓ LA ACTUALIZACIÓN
    if ($newPhotoCreated && $newFile && is_file($newFile)) {
        unlink($newFile);
    }

    error_log('Error actualizando usuario: ' . $e->getMessage());

    if (isset($supa_conn) && $supa_conn) {
        pg_close($supa_conn);
    }

    http_response_code(400);
    exit('Ocurrió un error al actualizar el perfil. Revisa el registro de errores de PHP.');
}
?>
