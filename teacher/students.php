<?php
/**
 * Superseded by the Faculty Desk, which does everything this page did plus
 * year groups, filtering and sorting. Kept as a redirect so existing links
 * and bookmarks still resolve.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_login('teacher', 'admin');
redirect('teacher/faculty.php');
