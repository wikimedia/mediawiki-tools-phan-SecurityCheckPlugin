<?php

/** @return-taint html */
function getHTML() {
	return 'placeholder';
}

class TestDuplicateIssues {
	private $val;

	function firstSet() {
		$this->val = getHTML();
		echo $this->val; // Only one issue must be emitted for this line.
	}

	function setVal( $x ) {
		$this->val = $x;
	}

	function secondSet() {
		$this->setVal( $_GET['a'] );
	}
}
