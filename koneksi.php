<?php
date_default_timezone_set("Asia/Jakarta");

$host = "localhost";
$user = "root";
$password = "";
$database = "angkutin_db";

$conn = mysqli_connect($host, $user, $password, $database);

if (!$conn) {
    die("Koneksi database gagal: " . mysqli_connect_error());
}

mysqli_set_charset($conn, "utf8mb4");
mysqli_query($conn, "SET time_zone = '+07:00'");
?>