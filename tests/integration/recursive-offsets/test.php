<?php

// A recursive call passes an offset of a parameter back to the same parameter. Each analysis of the call must not
// put the sink taint of the parameter at that offset again: the offsets nest, and the size of the taint grows
// exponentially with the number of recursive calls. The two classes differ only in the number of recursive calls
// (2 and 5): the debug lines must be the same. Before the fix, FiveCalls used about 70MB and 7 s.

class TwoCalls {
	public function expand( $root ) {
		$stack = [ $root ];
		while ( rand() ) {
			$iteratorNode =& $stack[rand()];
			if ( is_array( $iteratorNode ) ) {
				$node = $iteratorNode[rand()];
			} else {
				$node = $stack[rand()];
			}
			[ $name, $children ] = $node;
			if ( $name === 'sink' ) {
				$this->sink( $children[0] );
			} elseif ( $name === 'a' ) {
				$this->expand( $children );
			} elseif ( $name === 'b' ) {
				$this->expand( $children );
			}
		}
	}

	public function implode( ...$args ) {
		foreach ( $args as $root ) {
			foreach ( $root as $node ) {
				$this->expand( $node );
			}
		}
	}

	/** @param-taint $value exec_html */
	public function sink( $value ) {
	}
}
'@taint-check-debug-method-first-arg TwoCalls::implode';

class FiveCalls {
	public function expand( $root ) {
		$stack = [ $root ];
		while ( rand() ) {
			$iteratorNode =& $stack[rand()];
			if ( is_array( $iteratorNode ) ) {
				$node = $iteratorNode[rand()];
			} else {
				$node = $stack[rand()];
			}
			[ $name, $children ] = $node;
			if ( $name === 'sink' ) {
				$this->sink( $children[0] );
			} elseif ( $name === 'a' ) {
				$this->expand( $children );
			} elseif ( $name === 'b' ) {
				$this->expand( $children );
			} elseif ( $name === 'c' ) {
				$this->expand( $children );
			} elseif ( $name === 'd' ) {
				$this->expand( $children );
			} elseif ( $name === 'e' ) {
				$this->expand( $children );
			}
		}
	}

	public function implode( ...$args ) {
		foreach ( $args as $root ) {
			foreach ( $root as $node ) {
				$this->expand( $node );
			}
		}
	}

	/** @param-taint $value exec_html */
	public function sink( $value ) {
	}
}
'@taint-check-debug-method-first-arg FiveCalls::implode';
