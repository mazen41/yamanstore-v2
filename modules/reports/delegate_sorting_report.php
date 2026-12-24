<?php
session_start(); require_once __DIR__.'/../../includes/report_access.php';
if(empty($_SESSION['user_id'])){header('Location: ../../login.php');exit();}
require_once '../../config/database.php';
$page_title='تقرير فرز المندوب';
$delegate=true;
require __DIR__.'/_sorting_report_view.php';
