<?php
require_once __DIR__ . '/../lib/AIGenerator.php';

$text = file_get_contents(__DIR__ . '/syllabus.txt');

$result = AIGenerator::parseOverallSyllabus($text);
echo json_encode($result, JSON_PRETTY_PRINT);
