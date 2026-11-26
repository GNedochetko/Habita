<?php
	require_once dirname(__DIR__).'/habita/environment.php';
	habita_cloud_bootstrap();
	define('APP_TITLE', 'Habita');
	define('TIMEZONE', 'America/Sao_Paulo');
	define('DEFAULT_LANGUAGE', 'pt');
	define('HABITA_LANGUAGE', 'pt');
	define('DEFAULT_THEME', 'bootstrap');
	define('NO_THEME_SELECTION', true);
	define('datalist_date_format', 'dmY');
	define('datalist_date_separator', '/');
	// support for HTTPS proxies
	if(
		!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
		&& strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) == 'https'
	) $_SERVER['HTTPS'] = 'on';

	// real IP in case of proxies
	if(!empty($_SERVER['HTTP_X_FORWARDED_FOR']))
		$_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_FORWARDED_FOR'];
