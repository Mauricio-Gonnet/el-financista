<?php
// Copiá este archivo como config.php (en la misma carpeta) y completá los datos
// de la base que creaste en cPanel > Bases de datos MySQL.
// config.php no se sube a GitHub.
return [
    'db_dsn' => 'mysql:host=localhost;dbname=USUARIO_financista;charset=utf8mb4',
    'db_user' => 'USUARIO_financista',
    'db_pass' => 'LA_CONTRASEÑA',
    'timezone' => 'America/Montevideo',
    'debug' => false,
    // Administración (admin.php). Para generar el hash: php -r "echo password_hash('tu-clave', PASSWORD_DEFAULT);"
    'admin_user' => 'mauricio',
    'admin_pass_hash' => '',
    // De dónde se bajan las actualizaciones.
    'github_repo' => 'Mauricio-Gonnet/el-financista',
    'github_token' => '', // solo si el repositorio es privado
];
