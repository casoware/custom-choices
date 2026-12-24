<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

/**
 * The stable, public codes of everything that can be wrong with a definition, a selection, a cart or an import.
 */
enum IssueCode: string {
	case MalformedInput       = 'malformed_input';
	case UnexpectedProperty   = 'unexpected_property';
	case UnknownNode          = 'unknown_node';
	case UnknownOption        = 'unknown_option';
	case DuplicatePath        = 'duplicate_path';
	case LimitExceeded        = 'limit_exceeded';
	case Required             = 'required';
	case InactiveAnswer       = 'inactive_answer';
	case HiddenOption         = 'hidden_option';
	case MultipleAnswers      = 'multiple_answers';
	case SelectionCount       = 'selection_count';
	case TooShort             = 'too_short';
	case TooLong              = 'too_long';
	case InvalidFormat        = 'invalid_format';
	case OutOfRange           = 'out_of_range';
	case InvalidStep          = 'invalid_step';
	case MissingAttribute     = 'missing_attribute';
	case InvalidAttribute     = 'invalid_attribute';
	case VariationMismatch    = 'variation_mismatch';
	case IncompatibleChoice   = 'incompatible_choice';
	case NoValidChoice        = 'no_valid_choice';
	case QuantityRange        = 'quantity_range';
	case BoxSize              = 'box_size';
	case ComponentOnly        = 'component_only';
	case ComponentOnlyDetach  = 'component_only_detach';
	case RequiredChoices      = 'required_choices';
	case NotAComponent        = 'not_a_component';
	case NotForSale           = 'not_for_sale';
	case ProductUnavailable   = 'product_unavailable';
	case MissingPrice         = 'missing_price';
	case MissingSku           = 'missing_sku';
	case OutOfStock           = 'out_of_stock';
	case InsufficientStock    = 'insufficient_stock';
	case StaleRevision        = 'stale_revision';
	case QuoteChanged         = 'quote_changed';
	case CartConflict         = 'cart_conflict';
	case RequestConflict      = 'request_conflict';
	case GroupGone            = 'group_gone';
	case LinkedItem           = 'linked_item';
	case LeaseBusy            = 'lease_busy';
	case CommitFailed         = 'commit_failed';
	case RateLimited          = 'rate_limited';
	case IdCollision          = 'id_collision';
	case Cycle                = 'cycle';
	case InvalidDefault       = 'invalid_default';
	case Unreachable          = 'unreachable';
	case InvalidReference     = 'invalid_reference';
	case AmbiguousReplacement = 'ambiguous_replacement';
	case UnmappedComponent    = 'unmapped_component';
	case UnsupportedField     = 'unsupported_field';
	case UnsupportedPriceType = 'unsupported_price_type';
	case SourceChanged        = 'source_changed';
	case OwnerConflict        = 'owner_conflict';
	case DuplicateKey         = 'duplicate_key';
	case MalformedSource      = 'malformed_source';
}
