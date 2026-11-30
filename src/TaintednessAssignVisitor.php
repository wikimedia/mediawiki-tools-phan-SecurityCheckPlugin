<?php declare( strict_types = 1 );

namespace SecurityCheckPlugin;

use ast\Node;
use Closure;
use Phan\CodeBase;
use Phan\Exception\IssueException;
use Phan\Exception\NodeException;
use Phan\Exception\UnanalyzableException;
use Phan\Language\Context;
use Phan\Language\Element\GlobalVariable;
use Phan\Language\Element\Property;
use Phan\Language\Element\TypedElementInterface;
use Phan\PluginV3\PluginAwareBaseAnalysisVisitor;

/**
 * @see \Phan\Analysis\AssignmentVisitor
 */
class TaintednessAssignVisitor extends PluginAwareBaseAnalysisVisitor {
	use TaintednessBaseVisitor;

	/** @var Taintedness */
	private $rightTaint;

	/** @var Taintedness */
	private $errorTaint;

	/** @var MethodLinks */
	private $errorLinks;

	/** @var CausedByLines */
	private $rightError;

	/** @var MethodLinks */
	private $rightLinks;

	/** @var bool|null */
	private $rhsIsArray;

	/** @var Closure|null */
	private $rhsIsArrayGetter;

	/** @var int */
	private $dimDepth;

	/**
	 * @inheritDoc
	 * @param Taintedness $rightTaint
	 * @param CausedByLines $rightLines
	 * @param MethodLinks $rightLinks
	 * @param Taintedness $errorTaint
	 * @param MethodLinks $errorLinks
	 * @param Closure|bool $rhsIsArrayOrGetter
	 * @phan-param Closure():bool|bool $rhsIsArrayOrGetter
	 * @param int $depth
	 * @param bool $keepsCurrentLines Keep all the current lines of the LHS, also when overriding. Use it for a
	 *   compound assignment (e.g. `.=`): the new value contains the current value, but the current lines are not
	 *   inputs of the new step.
	 */
	public function __construct(
		CodeBase $code_base,
		Context $context,
		Taintedness $rightTaint,
		CausedByLines $rightLines,
		MethodLinks $rightLinks,
		Taintedness $errorTaint,
		MethodLinks $errorLinks,
		$rhsIsArrayOrGetter,
		int $depth = 0,
		private readonly bool $keepsCurrentLines = false
	) {
		parent::__construct( $code_base, $context );
		$this->rightTaint = $rightTaint;
		$this->rightError = $rightLines;
		$this->rightLinks = $rightLinks;
		$this->errorTaint = $errorTaint;
		$this->errorLinks = $errorLinks;
		if ( is_callable( $rhsIsArrayOrGetter ) ) {
			$this->rhsIsArrayGetter = $rhsIsArrayOrGetter;
		} else {
			$this->rhsIsArray = $rhsIsArrayOrGetter;
		}
		$this->dimDepth = $depth;
	}

	private function isRHSArray(): bool {
		if ( $this->rhsIsArray !== null ) {
			return $this->rhsIsArray;
		}
		$this->rhsIsArray = ( $this->rhsIsArrayGetter )();
		return $this->rhsIsArray;
	}

	public function visitArray( Node $node ): void {
		$numKey = 0;
		foreach ( $node->children as $child ) {
			if ( $child === null ) {
				$numKey++;
				continue;
			}
			if ( !$child instanceof Node || $child->kind !== \ast\AST_ARRAY_ELEM ) {
				// Syntax error.
				return;
			}
			$key = $child->children['key'] !== null ? $this->resolveOffset( $child->children['key'] ) : $numKey++;
			$value = $child->children['value'];
			if ( !$value instanceof Node ) {
				// Syntax error, don't crash, and bail out immediately.
				return;
			}
			$childVisitor = new self(
				$this->code_base,
				$this->context,
				$this->rightTaint->getTaintednessForOffsetOrWhole( $key ),
				$this->rightError->getForDim( $key ),
				$this->rightLinks->getForDim( $key ),
				$this->errorTaint->getTaintednessForOffsetOrWhole( $key ),
				$this->errorLinks->getForDim( $key ),
				// @phan-suppress-next-line PhanTypeMismatchArgumentNullable
				$this->rhsIsArray ?? $this->rhsIsArrayGetter,
				$this->dimDepth
			);
			$childVisitor( $value );
		}
	}

	public function visitVar( Node $node ): void {
		try {
			$var = $this->getCtxN( $node )->getVariable();
		} catch ( NodeException | IssueException ) {
			return;
		}
		$this->doAssignmentSingleElement( $var );
	}

	public function visitProp( Node $node ): void {
		try {
			$prop = $this->getCtxN( $node )->getProperty( false );
		} catch ( NodeException | IssueException | UnanalyzableException ) {
			$prop = null;
		}
		$exprNode = $node->children['expr'];
		if ( $prop && self::isStdClassProp( $prop ) ) {
			$isStdClass = true;
		} else {
			if ( $prop ) {
				$this->doAssignmentSingleElement( $prop );
			}
			// The prop name may be unknown, or the object may be stdClass or another class.
			$isStdClass = $exprNode instanceof Node && $this->nodeCanBeStdClass( $exprNode );
		}

		if ( $isStdClass && $exprNode instanceof Node ) {
			// The taint of stdClass props is not stored in the Property object (see setTaintedness). Store it in the
			// taint of the object, at the offset with the name of the prop, as for $obj['prop'] = ...
			$this->assignAtOffset( $node->children['prop'], $exprNode );
		}
	}

	public function visitStaticProp( Node $node ): void {
		try {
			$prop = $this->getCtxN( $node )->getProperty( true );
		} catch ( NodeException | IssueException | UnanalyzableException ) {
			return;
		}
		$this->doAssignmentSingleElement( $prop );
	}

	/**
	 * If we're assigning an SQL tainted value as an array key
	 * or as the value of a numeric key, then set NUMKEY taint.
	 */
	private function maybeAddNumkeyOnAssignmentLHS( Node $dimLHS ): void {
		if ( $this->rightTaint->has( SecurityCheckPlugin::SQL_NUMKEY_TAINT ) ) {
			// Already there, no need to add it again.
			return;
		}

		$dim = $dimLHS->children['dim'];
		if (
			$this->rightTaint->has( SecurityCheckPlugin::SQL_TAINT )
			&& ( $dim === null || $this->nodeCanBeIntKey( $dim ) )
			&& !$this->isRHSArray()
		) {
			$this->rightTaint = $this->rightTaint->with( SecurityCheckPlugin::SQL_NUMKEY_TAINT );
			$this->errorTaint = $this->errorTaint->with( SecurityCheckPlugin::SQL_NUMKEY_TAINT );
		}
	}

	public function visitDim( Node $node ): void {
		if ( !$node->children['expr'] instanceof Node ) {
			// Invalid syntax.
			return;
		}
		$this->assignAtOffset( $node->children['dim'], $node->children['expr'], $node );
	}

	/**
	 * Assign the RHS at the given offset of the given expression.
	 *
	 * @param Node|mixed $dimNode The offset, or null for $x[] = ...
	 * @param Node $exprNode
	 * @param Node|null $dimLHS The AST_DIM node, if any. It is used for the NUMKEY taint.
	 */
	private function assignAtOffset( mixed $dimNode, Node $exprNode, ?Node $dimLHS = null ): void {
		if ( $dimNode === null ) {
			$curOff = null;
		} else {
			$curOff = $this->resolveOffset( $dimNode );
		}
		$this->dimDepth++;
		$dimTaintWithErr = $this->getTaintedness( $dimNode );
		$dimTaintInt = $dimTaintWithErr->getTaintedness()->get();
		$this->rightTaint = $this->rightTaint->asMaybeMovedAtOffset( $curOff, $dimTaintInt );
		$dimLinks = $dimTaintWithErr->getMethodLinks()->getLinksCollapsing();
		$this->rightLinks = $this->rightLinks->asMaybeMovedAtOffset( $curOff, $dimLinks );
		$dimError = $dimTaintWithErr->getError()->asAllMovedToKeys();
		$this->rightError = $this->rightError->asAllMaybeMovedAtOffset( $curOff )->asMergedWith( $dimError );
		$this->errorTaint = $this->errorTaint->asMaybeMovedAtOffset( $curOff, $dimTaintInt );
		$this->errorLinks = $this->errorLinks->asMaybeMovedAtOffset( $curOff, $dimLinks );
		if ( $dimLHS ) {
			$this->maybeAddNumkeyOnAssignmentLHS( $dimLHS );
		}
		$this( $exprNode );
	}

	private function doAssignmentSingleElement(
		TypedElementInterface $variableObj
	): void {
		$globalVarObj = $variableObj instanceof GlobalVariable ? $variableObj->getElement() : null;

		// Make sure assigning to $this->bar doesn't kill the whole prop taint.
		// Note: If there is a local variable that is a reference to another non-local variable, this will not
		// affect the non-local one (Pass by reference arguments are handled separately and work as expected).
		// TODO Should we also check for normal Variables in the global scope? See test setafterexec
		$override = !( $variableObj instanceof Property ) && !$globalVarObj;

		$overrideTaint = $override;
		if ( $this->dimDepth > 0 ) {
			$curTaint = self::getTaintednessRaw( $variableObj );
			if ( $curTaint ) {
				$newTaint = $override
					? $curTaint->asMergedForAssignment( $this->rightTaint, $this->dimDepth )
					: $curTaint->asMergedWith( $this->rightTaint );
			} else {
				$newTaint = $this->rightTaint;
			}
			$overrideTaint = true;
		} else {
			$newTaint = $this->rightTaint;
		}
		$this->setTaintedness( $variableObj, $newTaint, $overrideTaint );

		if ( $globalVarObj ) {
			// Merge the taint on the "true" global object, too
			if ( $this->dimDepth > 0 ) {
				$curGlobalTaint = self::getTaintednessRaw( $globalVarObj );
				if ( $curGlobalTaint ) {
					$newGlobalTaint = $curGlobalTaint->asMergedWith( $this->rightTaint );
				} else {
					$newGlobalTaint = $this->rightTaint;
				}
				$overrideGlobalTaint = true;
			} else {
				$newGlobalTaint = $this->rightTaint;
				$overrideGlobalTaint = false;
			}
			$this->setTaintedness( $globalVarObj, $newGlobalTaint, $overrideGlobalTaint );
		}

		if ( $this->dimDepth > 0 ) {
			$curLinks = self::getMethodLinks( $variableObj ) ?? MethodLinks::emptySingleton();
			$newLinks = $override
				? $curLinks->asMergedForAssignment( $this->rightLinks, $this->dimDepth )
				: $curLinks->asMergedWith( $this->rightLinks );
			$overrideLinks = true;
		} else {
			$newLinks = $this->rightLinks;
			$overrideLinks = $override;
		}
		$this->mergeTaintDependencies( $variableObj, $newLinks, $overrideLinks );
		if ( $globalVarObj ) {
			// Merge dependencies on the global copy as well
			if ( $this->dimDepth > 0 ) {
				$curGlobalLinks = self::getMethodLinks( $globalVarObj );
				$newGlobalLinks = $curGlobalLinks
					? $curGlobalLinks->asMergedWith( $this->rightLinks )
					: $this->rightLinks;
				$overrideGlobalLinks = true;
			} else {
				$newGlobalLinks = $this->rightLinks;
				$overrideGlobalLinks = false;
			}
			$this->mergeTaintDependencies( $globalVarObj, $newGlobalLinks, $overrideGlobalLinks );
		}

		$curLine = $this->getCausedByStepToAdd(
			$this->errorTaint,
			$this->errorLinks,
			CausedByStep::ROLE_ASSIGNMENT,
		);
		// The current lines that stay are not inputs of the new step, because the new step gets its value only from
		// the RHS. In a compound assignment (e.g. `$a .= $b`), all current lines stay: the new value contains the
		// current value. In an assignment to an offset, all current lines stay, without the replaced offsets if
		// overriding. In other assignments, no current line stays if overriding. For example, after
		// `$a['x'] = $b; $a['y'] = $c;`, the step of the second assignment does not lead to the step of the first.
		if ( $this->keepsCurrentLines ) {
			$curError = self::getCausedByRaw( $variableObj ) ?? CausedByLines::emptySingleton();
		} elseif ( $this->dimDepth > 0 ) {
			$curError = self::getCausedByRaw( $variableObj ) ?? CausedByLines::emptySingleton();
			if ( $override ) {
				// Remove the replaced offsets from the current lines, because they are now irrelevant. A line that is
				// also in the RHS (e.g. in `$a['u'] = $a['u'] . $x;`) gets its data for the offset back from the RHS.
				$curError = $curError->withoutKeysReplacedBy( $this->rightTaint, $this->rightLinks, $this->dimDepth );
			}
		} else {
			$curError = $override
				? CausedByLines::emptySingleton()
				: self::getCausedByRaw( $variableObj ) ?? CausedByLines::emptySingleton();
		}
		$newOverallError = $curError
			->withAddedLineFrom( $this->rightError, $curLine, $this->errorTaint, $this->errorLinks );
		self::setCausedByRaw( $variableObj, $newOverallError );

		if ( $globalVarObj ) {
			// We never override on global variables. The global variable can get other
			// values in other functions, and the analysis does not know the order of the functions.
			$curGlobalError = self::getCausedByRaw( $globalVarObj ) ?? CausedByLines::emptySingleton();
			$newOverallGlobalError = $curGlobalError
				->withAddedLineFrom( $this->rightError, $curLine, $this->errorTaint, $this->errorLinks );
			self::setCausedByRaw( $globalVarObj, $newOverallGlobalError );
		}
	}
}
