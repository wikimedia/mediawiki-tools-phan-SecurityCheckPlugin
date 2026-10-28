<?php

// Test where a function call results in both an immediate issue, and a delayed issue due to writing to a property.

( static function () {
	$obj = new EscapesInputAndToString();
	$obj->storeAndEscape( getEscapedValue() ); // DoubleEscaped caused by 14, 15, 16 (in this order)
} )();

class EscapesInputAndToString {
	private $stored = [];

	public function storeAndEscape( ...$args ) {
		$this->stored = $args;
		foreach ( $this->stored as $arg ) {
			htmlspecialchars( $arg ); // TODO: DoubleEscaped caused by 15, 14, 7, annotations (in this order)
		}
	}
}

/** @return-taint escaped */
function getEscapedValue(): string {
	return 'hardcoded';
}
