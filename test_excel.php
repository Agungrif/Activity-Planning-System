
<?php
require __DIR__ . '/vendor/autoload.php';

if (class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
    echo 'BERHASIL: PhpSpreadsheet siap digunakan.';
} else {
    echo 'GAGAL: PhpSpreadsheet belum terbaca.';
}