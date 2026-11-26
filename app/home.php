<?php
if (!isset($Translation)) { header('Location: index.php'); exit; }
if (Authentication::isGuest()) { header('Location: index.php?signIn=1'); exit; }
include __DIR__ . '/header.php';
require __DIR__ . (habita_profile() && habita_profile()['role']==='tenant' ? '/habita/tenant-dashboard.php' : '/habita/dashboard.php');
include __DIR__ . '/footer.php';
