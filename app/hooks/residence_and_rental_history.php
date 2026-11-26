<?php
	// For help on using hooks, please refer to https://bigprof.com/appgini/help/working-with-generated-web-database-application/hooks

	function residence_and_rental_history_init(&$options, $memberInfo, &$args) {
		/* Inserted by Search Page Maker for AppGini on 2020-11-18 12:19:27 */
		$options->FilterPage = 'hooks/residence_and_rental_history_filter.php';
		/* End of Search Page Maker for AppGini code */


		return TRUE;
	}

	function residence_and_rental_history_header($contentType, $memberInfo, &$args) {
		$header='';

		switch($contentType) {
			case 'tableview':
				$header='';
				break;

			case 'detailview':
				$header='';
				break;

			case 'tableview+detailview':
				$header='';
				break;

			case 'print-tableview':
				$header='';
				break;

			case 'print-detailview':
				$header='';
				break;

			case 'filters':
				$header='';
				break;
		}

		return $header;
	}

	function residence_and_rental_history_footer($contentType, $memberInfo, &$args) {
		$footer='';

		switch($contentType) {
			case 'tableview':
				$footer='';
				break;

			case 'detailview':
				$footer='';
				break;

			case 'tableview+detailview':
				$footer='';
				break;

			case 'print-tableview':
				$footer='';
				break;

			case 'print-detailview':
				$footer='';
				break;

			case 'filters':
				$footer='';
				break;
		}

		return $footer;
	}

	function residence_and_rental_history_before_insert(&$data, $memberInfo, &$args) {
		return habita_validate('residence_and_rental_history', $data, $args);
	}

	function residence_and_rental_history_after_insert($data, $memberInfo, &$args) {
		habita_changed('residence_and_rental_history', $data, 'insert', $args);

		return TRUE;
	}

	function residence_and_rental_history_before_update(&$data, $memberInfo, &$args){
		return habita_validate('residence_and_rental_history', $data, $args);
	}

	function residence_and_rental_history_after_update($data, $memberInfo, &$args) {
		habita_changed('residence_and_rental_history', $data, 'update', $args);

		return TRUE;
	}

	function residence_and_rental_history_before_delete($selectedID, &$skipChecks, $memberInfo, &$args) {

		return TRUE;
	}

	function residence_and_rental_history_after_delete($selectedID, $memberInfo, &$args) {
		habita_activity('residence_and_rental_history', $selectedID, 'delete');

	}

	function residence_and_rental_history_dv($selectedID, $memberInfo, &$html, &$args) {

	}

	function residence_and_rental_history_csv($query, $memberInfo, &$args) {

		return $query;
	}
	function residence_and_rental_history_batch_actions(&$args) {

		return [];
	}
