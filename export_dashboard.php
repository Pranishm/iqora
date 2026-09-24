<?php
// Spoof a student session
$_SERVER['REQUEST_URI'] = '/student/dashboard.php';
$_SERVER['SCRIPT_NAME'] = '/student/dashboard.php';
session_start();
$_SESSION['uid'] = 5; // Use ID 5 (Pranish) based on previous logs

ob_start();
require __DIR__ . '/student/dashboard.php';
$html = ob_get_clean();

file_put_contents(__DIR__ . '/iqora-vercel/student/dashboard.html', $html);
echo "Exported to dashboard.html\n";
