<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

use Phan\Language\Element\FunctionInterface;

/**
 * This class represents caused-by lines for a function-like:
 * - Lines in genericLines are for taintedness that is added inside the function, regardless of parameters; these
 *   have a Taintedness object associated, while the associated links are always empty.
 * - Lines in (variadic)paramSinkLines are those inside a function that EXEC the arguments. These also have a
 *   Taintedness object associated, and no links. Their preceding lines are the lines that take the value of the
 *   parameter to the sink lines. These preceding lines have links to the parameter, or they are lines of a call that
 *   passes the parameter to another function (see {@see CausedByLines::withAddedSinkLines}).
 * - Lines in (variadic)paramPreservedLines are responsible for putting a parameter inside the return value. These have
 *   a safe Taintedness associated, and usually non-empty links.
 */
class FunctionCausedByLines {
	/** @var CausedByLines */
	private $genericLines;
	/** @var CausedByLines[] */
	private $paramSinkLines = [];
	/** @var CausedByLines[] */
	private $paramPreservedLines = [];
	/** @var int|null Index of a variadic parameter, if any */
	private $variadicParamIndex;
	/** @var CausedByLines|null */
	private $variadicParamSinkLines;
	/** @var CausedByLines|null */
	private $variadicParamPreservedLines;

	public function __construct() {
		$this->genericLines = CausedByLines::emptySingleton();
	}

	public static function emptySingleton(): self {
		static $singleton;
		if ( !$singleton ) {
			$singleton = new self();
		}
		return $singleton;
	}

	/**
	 * @suppress PhanUnreferencedPublicMethod
	 */
	public function getGenericLines(): CausedByLines {
		return $this->genericLines;
	}

	/**
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taint
	 * @param ?MethodLinks $links
	 * @param CausedByLines|null $inputs If given, the lines that give their value to $lines.
	 */
	public function withAddedGenericLines(
		array $lines,
		Taintedness $taint,
		?MethodLinks $links = null,
		?CausedByLines $inputs = null
	): self {
		$inputs ??= CausedByLines::emptySingleton();
		$newLines = $this->genericLines->withAddedLinesFrom( $inputs, $lines, $taint, $links );
		if ( $newLines === $this->genericLines ) {
			return $this;
		}
		$ret = clone $this;
		$ret->genericLines = $newLines;
		return $ret;
	}

	public function withGenericLines( CausedByLines $lines ): self {
		$ret = clone $this;
		$ret->genericLines = $lines;
		return $ret;
	}

	/**
	 * @param int $param
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taint
	 * @param CausedByLines|null $calleeLines If $lines are for an argument of a call, these are the sink lines of the
	 *   parameter of the called function, see {@see CausedByLines::withAddedSinkLines}
	 * @param CausedByLines|null $precedingLines If given, the lines before $lines in the flow, for example the lines
	 *   of an argument. These lines are shown before $lines. They do not give taintedness to $lines. $lines do not
	 *   lead to the current lines: they are other sinks of the parameter.
	 * @param FunctionInterface|null $callee If $lines are an argument of a call, the called function
	 * @param int|null $argIndex If $lines are an argument of a call, the index of the argument
	 */
	public function withAddedParamSinkLines(
		int $param,
		array $lines,
		Taintedness $taint,
		?CausedByLines $calleeLines = null,
		?CausedByLines $precedingLines = null,
		?FunctionInterface $callee = null,
		?int $argIndex = null
	): self {
		assert( $param !== $this->variadicParamIndex );
		$curLines = $this->paramSinkLines[$param] ?? CausedByLines::emptySingleton();
		$newLines = self::addSinkLines( $curLines, $lines, $taint, $calleeLines, $precedingLines, $callee, $argIndex );
		if ( $newLines === $curLines ) {
			return $this;
		}
		$ret = clone $this;
		$ret->paramSinkLines[$param] = $newLines;
		return $ret;
	}

	/**
	 * @param CausedByLines $cur
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taint
	 * @param CausedByLines|null $calleeLines
	 * @param CausedByLines|null $precedingLines
	 * @param FunctionInterface|null $callee
	 * @param int|null $argIndex
	 */
	private static function addSinkLines(
		CausedByLines $cur,
		array $lines,
		Taintedness $taint,
		?CausedByLines $calleeLines,
		?CausedByLines $precedingLines,
		?FunctionInterface $callee,
		?int $argIndex
	): CausedByLines {
		$precedingLines ??= CausedByLines::emptySingleton();
		$calleeLines ??= CausedByLines::emptySingleton();
		// Do not make $lines lead to the current roots. They are other sinks of the parameter, and their value does not
		// go into $lines.
		return $cur->asMergedWith(
			$precedingLines->withAddedSinkLines( $lines, $taint, $calleeLines, $callee, $argIndex )
		);
	}

	/**
	 * @param int $param
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taint
	 * @param ?MethodLinks $links
	 * @param CausedByLines|null $inputs If given, the lines that give their value to $lines.
	 */
	public function withAddedParamPreservedLines(
		int $param,
		array $lines,
		Taintedness $taint,
		?MethodLinks $links = null,
		?CausedByLines $inputs = null
	): self {
		assert( $param !== $this->variadicParamIndex );
		$curLines = $this->paramPreservedLines[$param] ?? CausedByLines::emptySingleton();
		$inputs ??= CausedByLines::emptySingleton();
		$newLines = $curLines->withAddedLinesFrom( $inputs, $lines, $taint, $links );
		if ( $newLines === $curLines ) {
			return $this;
		}
		$ret = clone $this;
		$ret->paramPreservedLines[$param] = $newLines;
		return $ret;
	}

	public function withParamSinkLines( int $param, CausedByLines $lines ): self {
		$ret = clone $this;
		$ret->paramSinkLines[$param] = $lines;
		return $ret;
	}

	public function withParamPreservedLines( int $param, CausedByLines $lines ): self {
		$ret = clone $this;
		$ret->paramPreservedLines[$param] = $lines;
		return $ret;
	}

	public function withVariadicParamSinkLines( int $param, CausedByLines $lines ): self {
		$ret = clone $this;
		$ret->variadicParamIndex = $param;
		$ret->variadicParamSinkLines = $lines;
		return $ret;
	}

	public function withVariadicParamPreservedLines( int $param, CausedByLines $lines ): self {
		$ret = clone $this;
		$ret->variadicParamIndex = $param;
		$ret->variadicParamPreservedLines = $lines;
		return $ret;
	}

	/**
	 * @param int $param
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taint
	 * @param CausedByLines|null $calleeLines See {@see self::withAddedParamSinkLines}
	 * @param CausedByLines|null $precedingLines See {@see self::withAddedParamSinkLines}
	 * @param FunctionInterface|null $callee See {@see self::withAddedParamSinkLines}
	 * @param int|null $argIndex See {@see self::withAddedParamSinkLines}
	 */
	public function withAddedVariadicParamSinkLines(
		int $param,
		array $lines,
		Taintedness $taint,
		?CausedByLines $calleeLines = null,
		?CausedByLines $precedingLines = null,
		?FunctionInterface $callee = null,
		?int $argIndex = null
	): self {
		assert( !isset( $this->paramSinkLines[$param] ) && !isset( $this->paramPreservedLines[$param] ) );
		$curLines = $this->variadicParamSinkLines ?? CausedByLines::emptySingleton();
		$newLines = self::addSinkLines( $curLines, $lines, $taint, $calleeLines, $precedingLines, $callee, $argIndex );
		if ( $newLines === $curLines ) {
			return $this;
		}
		$ret = clone $this;
		$ret->variadicParamIndex = $param;
		$ret->variadicParamSinkLines = $newLines;
		return $ret;
	}

	/**
	 * @param int $param
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taint
	 * @param ?MethodLinks $links
	 * @param CausedByLines|null $inputs If given, the lines that give their value to $lines.
	 */
	public function withAddedVariadicParamPreservedLines(
		int $param,
		array $lines,
		Taintedness $taint,
		?MethodLinks $links = null,
		?CausedByLines $inputs = null
	): self {
		assert( !isset( $this->paramSinkLines[$param] ) && !isset( $this->paramPreservedLines[$param] ) );
		$curLines = $this->variadicParamPreservedLines ?? CausedByLines::emptySingleton();
		$inputs ??= CausedByLines::emptySingleton();
		$newLines = $curLines->withAddedLinesFrom( $inputs, $lines, $taint, $links );
		if ( $newLines === $curLines ) {
			return $this;
		}
		$ret = clone $this;
		$ret->variadicParamIndex = $param;
		$ret->variadicParamPreservedLines = $newLines;
		return $ret;
	}

	/**
	 * @return int[]
	 */
	public function getParamSinkKeysNoVariadic(): array {
		return array_keys( $this->paramSinkLines );
	}

	/**
	 * @return int[]
	 */
	public function getParamPreservedKeysNoVariadic(): array {
		return array_keys( $this->paramPreservedLines );
	}

	public function getVariadicParamIndex(): ?int {
		return $this->variadicParamIndex;
	}

	public function getParamSinkLines( int $param ): CausedByLines {
		if ( isset( $this->paramSinkLines[$param] ) ) {
			return $this->paramSinkLines[$param];
		}
		if (
			$this->variadicParamIndex !== null && $param >= $this->variadicParamIndex &&
			$this->variadicParamSinkLines
		) {
			return $this->variadicParamSinkLines;
		}
		return CausedByLines::emptySingleton();
	}

	public function getParamPreservedLines( int $param ): CausedByLines {
		if ( isset( $this->paramPreservedLines[$param] ) ) {
			return $this->paramPreservedLines[$param];
		}
		if (
			$this->variadicParamIndex !== null && $param >= $this->variadicParamIndex &&
			$this->variadicParamPreservedLines
		) {
			return $this->variadicParamPreservedLines;
		}
		return CausedByLines::emptySingleton();
	}

	/**
	 * @codeCoverageIgnore
	 */
	public function toString(): string {
		$str = "{\nGeneric: " . $this->genericLines->toDebugString() . ",\n";
		foreach ( $this->paramSinkLines as $par => $lines ) {
			$str .= "$par (sink): " . $lines->toDebugString() . ",\n";
		}
		foreach ( $this->paramPreservedLines as $par => $lines ) {
			$str .= "$par (preserved): " . $lines->toDebugString() . ",\n";
		}
		if ( $this->variadicParamSinkLines ) {
			$str .= "...{$this->variadicParamIndex} (sink): " . $this->variadicParamSinkLines->toDebugString() . "\n";
		}
		if ( $this->variadicParamPreservedLines ) {
			$str .= "...{$this->variadicParamIndex} (preserved): " .
				$this->variadicParamPreservedLines->toDebugString() . "\n";
		}
		return "$str}";
	}

	/**
	 * @codeCoverageIgnore
	 */
	public function __toString(): string {
		return $this->toString();
	}
}
