<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

use LogicException;

/**
 * Value object that represents a single step in the caused-by lines, i.e. what caused (part of) the taintedness of
 * something: either a location in the code, or a different description.
 *
 * Instances are shared: there is only one instance for each step. Thus, the identity operator can compare two steps.
 */
class CausedByStep {
	private const KIND_LOCATION = 1;
	private const KIND_BUILTIN = 2;
	private const KIND_ANNOTATIONS = 3;
	private const KIND_DESCRIPTION = 4;

	/** @var self[] Shared instances */
	private static array $instances = [];

	/** @var int One of the KIND_* constants */
	private int $kind;

	/** @var string File name for locations, function name for builtins and annotations, free text otherwise */
	private string $subject;

	/** @var int Line number for locations, 0 otherwise */
	private int $line;

	private function __construct( int $kind, string $subject, int $line ) {
		$this->kind = $kind;
		$this->subject = $subject;
		$this->line = $line;
	}

	private static function getInstance( int $kind, string $subject, int $line = 0 ): self {
		$key = "$kind:$subject:$line";
		self::$instances[$key] ??= new self( $kind, $subject, $line );
		return self::$instances[$key];
	}

	/**
	 * A line in a file.
	 */
	public static function newLocation( string $file, int $line ): self {
		return self::getInstance( self::KIND_LOCATION, $file, $line );
	}

	/**
	 * Taintedness that is hardcoded for the given function.
	 */
	public static function newBuiltin( string $funcName ): self {
		return self::getInstance( self::KIND_BUILTIN, $funcName );
	}

	/**
	 * Taintedness from annotations in the docblock of the given function.
	 */
	public static function newAnnotations( string $funcName ): self {
		return self::getInstance( self::KIND_ANNOTATIONS, $funcName );
	}

	/**
	 * Any other cause, described with the given text.
	 */
	public static function newDescription( string $text ): self {
		return self::getInstance( self::KIND_DESCRIPTION, $text );
	}

	public function isBuiltin(): bool {
		return $this->kind === self::KIND_BUILTIN;
	}

	/**
	 * Get the representation of this step for issue messages.
	 */
	public function toStringForIssue(): string {
		return match ( $this->kind ) {
			// Use a + instead of : so that the string can be pasted into a vim command line.
			self::KIND_LOCATION => $this->subject . ' +' . $this->line,
			self::KIND_BUILTIN => 'Builtin-' . $this->subject,
			self::KIND_ANNOTATIONS => 'annotations in ' . $this->subject,
			self::KIND_DESCRIPTION => $this->subject,
			default => throw new LogicException( "Unexpected kind $this->kind" ),
		};
	}

	/**
	 * Get the representation of this step for debugging purposes only.
	 */
	public function toDebugString(): string {
		return $this->toStringForIssue();
	}
}
