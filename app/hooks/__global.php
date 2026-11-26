<?php
	require_once __DIR__ . '/../habita/bootstrap.php';
	// For help on using hooks, please refer to https://bigprof.com/appgini/help/working-with-generated-web-database-application/hooks

	function login_ok($memberInfo, &$args) {

		return '';
	}

	function login_failed($attempt, &$args) {

	}

	function member_activity($memberInfo, $activity, &$args) {
		switch($activity) {
			case 'pending':
				break;

			case 'automatic':
				break;

			case 'profile':
				break;

			case 'password':
				break;

		}
	}

	function sendmail_handler(&$pm) {

	}

	function child_records_config($childTable, $childLookupField, &$config) {

	}


function pwa_manifest($manifest) {
 $manifest['name']='Habita'; $manifest['short_name']='Habita';
 $manifest['theme_color']='#247358'; $manifest['background_color']='#f7f8f4';
 $manifest['icons']=[['src'=>'./habita/assets/mark.svg','sizes'=>'any','type'=>'image/svg+xml','purpose'=>'any']];
 return $manifest;
}
