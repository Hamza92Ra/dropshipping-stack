<?php
@define('APP', true);
require_once __DIR__ . '/../config.php';
logout_session();
redirect('/admin/login.php');
