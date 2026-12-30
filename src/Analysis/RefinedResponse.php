<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Analysis;

use Closure;
use Docuccino\Core\Inference\ComponentDeclaration;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\PayloadStatusT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\StatusMarkerT;
use Docuccino\Core\Inference\DType\StatusTextMarkerT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Inference\PhpStan\Support\ScalarFold;

/**
 * A response shape {@see ResponseShapeRefiner} recovered from a return PHPStan had erased to a bare
 * `JsonResponse`/`Response`: payload, folded HTTP status, explicit content type, and — when the payload is
 * an object — the arguments it was constructed with. Emitted back as the
 * `JsonResponse<payload, status, contentType, members>` {@see ClassT} the pipeline already understands (all
 * but the first two args are ours; the `response()->json()` extension emits only those two).
 *
 * Four members keep the recovery honest. `$statusSource` is the accessor a non-literal status reads from
 * — a forwarded parameter, or an accessor on an enum parameter (`$problem->status()`) — so the call site
 * can bind it once it knows the argument, while the callee's own analysis stays call-independent and
 * memoises by symbol alone; a status that folds to neither stays permissive. `$delegates` marks a
 * `return null`/void arm: framework delegation, neither a response nor a fold failure.
 * `$payloadParamProvenance` does the same job per payload member key, and a member reading the same
 * accessor as the status becomes a {@see StatusMarkerT} so the response-building seam can fill it with
 * whatever status the response ends up documented under. Provenance is transient, never serialised —
 * binding consumes it, and anything unresolved leaves the member widened.
 *
 * `$payloadMembers` is the object-payload counterpart of the shape rewriting the other three do in place:
 * a class type has no fields to pin a folded value into, so the constructor arguments live beside it, one
 * field per SUPPLIED argument ({@see UnknownT} until something folds it). Presence in that map is itself
 * the fact worth carrying — an argument passed at this call site is in this response's body whatever the
 * schema says about optionality — so an argument that isn't supplied at a hop leaves the map entirely
 * rather than widening. An argument that renders as an omission marker instead of a value supplies the key
 * only sometimes: its field is marked OPTIONAL, which says exactly that and claims nothing more. An object
 * built right where the response is carries, instead, the members its constructor writes from the status
 * the response is sent with — status markers keyed by property ({@see ConstructorEchoes}).
 *
 * `$component` travels beside all of that rather than inside the shape: it names the body rather than
 * describing it ({@see withComponent()}).
 *
 * `$transport` names the response class when it is a file, stream or redirect rather than a JSON one: the
 * status is all this recovers of those, and they are emitted as that class, never as a `JsonResponse`.
 *
 * @internal
 */
final readonly class RefinedResponse
{
    /**
     * @param  array<string, ParamAccessor>  $payloadParamProvenance  top-level payload member key → the accessor its value reads from
     */
    public function __construct(
        public ?DType $payload = null,
        public LiteralT|UnionT|null $status = null,
        public ?ParamAccessor $statusSource = null,
        public ?string $contentType = null,
        public bool $delegates = false,
        public array $payloadParamProvenance = [],
        public ?ArrayShapeT $payloadMembers = null,
        public ?ComponentDeclaration $component = null,
        public bool $statusOfPayload = false,
        public bool $statusUnread = false,
        public ?string $transport = null,
    ) {}

    /**
     * The `#[ErrorComponent]` the hop this shape came back through declared. The OUTERMOST declaring hop
     * on a render path wins, which is why this replaces rather than defers: a method's declaration names
     * what that method answers with, and the helper it built the body through is an implementation detail
     * of that answer. That is the half of the rule that matters — a `problem()` helper several arms share
     * can only ever speak for arms that declared nothing themselves, so annotating it cannot collapse the
     * arms into one name. Stamped per callee, so the memo stays a function of the symbol alone.
     */
    public function withComponent(ComponentDeclaration $component): self
    {
        return new self($this->payload, $this->status, $this->statusSource, $this->contentType, $this->delegates, $this->payloadParamProvenance, $this->payloadMembers, $component, $this->statusOfPayload, $this->statusUnread, transport: $this->transport);
    }

    /**
     * An object the framework renders by its own rules — a resource through its `toResponse()`. The status
     * is the object's to decide exactly as it is for the bare object (a resource's 201 for a model it just
     * created), so none is claimed here: {@see $statusOfPayload} emits a {@see PayloadStatusT} status, which
     * the adapter reads as "place it as the payload would be placed", and a chain's `->setStatusCode()` still
     * overrides it.
     */
    public static function renderedBy(DType $payload): self
    {
        return new self($payload, statusOfPayload: true);
    }

    /**
     * A file, stream or redirect response ({@see $transport}): the status its building call states, or the
     * parameter that status reads from, and no body, since the class and its call say what that is.
     */
    public static function transported(string $class, LiteralT|UnionT|null $status, ?ParamAccessor $statusSource): self
    {
        return new self(status: $status, statusSource: $statusSource, transport: $class);
    }

    /** A `return null`/void return: the framework handles it, so there's no response to document. */
    public static function delegation(): self
    {
        return new self(delegates: true);
    }

    /**
     * An everything-null shape isn't worth substituting for the bare type. An unread status is worth it
     * alone: the bare type would publish the framework's 200 where the code replaced it.
     */
    public function isDocumentable(): bool
    {
        return $this->payload !== null || $this->status !== null || $this->contentType !== null || $this->statusUnread;
    }

    /**
     * Labels the media type recovered from a header the helper set after building the response. Null
     * CLEARS it: a later header this build could not read may have replaced the one recovered here, and
     * the default media type is the honest answer where that cannot be told apart.
     */
    public function withContentType(?string $contentType): self
    {
        return new self($this->payload, $this->status, $this->statusSource, $contentType, $this->delegates, $this->payloadParamProvenance, $this->payloadMembers, $this->component, $this->statusOfPayload, $this->statusUnread, transport: $this->transport);
    }

    /**
     * Clears {@see $statusSource} so the bound shape reads as resolved. A union is every code the status
     * can take — each one a response the server can send ({@see ScalarFold::status()}).
     */
    public function withBoundStatus(LiteralT|UnionT $status): self
    {
        return new self($this->payload, $status, null, $this->contentType, $this->delegates, $this->payloadParamProvenance, $this->payloadMembers, $this->component, $this->statusOfPayload, transport: $this->transport);
    }

    /**
     * A status the code states but this cannot read (`->setStatusCode($request->integer('code'))`): it
     * replaces whatever the receiver carried, so neither that status nor the payload's own can stand, and
     * none is invented in their place.
     */
    public function withUnreadStatus(): self
    {
        return new self($this->payload, null, null, $this->contentType, $this->delegates, $this->payloadParamProvenance, $this->payloadMembers, $this->component, $this->statusOfPayload, statusUnread: true, transport: $this->transport);
    }

    /**
     * The body once something replaced it with one this read: nothing read off the one before — its members,
     * what they echoed, the component naming it, or a status it decided — stands.
     */
    public function withBody(DType $payload): self
    {
        return new self($payload, $this->status, $this->statusSource, $this->contentType, $this->delegates, transport: $this->transport, statusUnread: $this->statusUnread || $this->statusOfPayload);
    }

    /**
     * The body once something this cannot read may have rewritten it: nothing of the one it was built with
     * stands, so none is claimed.
     */
    public function withUnreadBody(): self
    {
        return new self(null, $this->status, $this->statusSource, $this->contentType, $this->delegates, [], null, $this->component, $this->statusOfPayload, $this->statusUnread, transport: $this->transport);
    }

    /**
     * Re-home a pass-through status onto an outer callee's parameter: the inner callee read its status from
     * parameter X, the outer call passed its own Y into X, so from out there the status reads through Y.
     */
    public function withStatusSource(?ParamAccessor $statusSource): self
    {
        return new self($this->payload, null, $statusSource, $this->contentType, $this->delegates, $this->payloadParamProvenance, $this->payloadMembers, $this->component, $this->statusOfPayload, $this->statusUnread, transport: $this->transport);
    }

    /**
     * @param  array<string, ParamAccessor>  $payloadParamProvenance
     */
    public function withPayload(?DType $payload, array $payloadParamProvenance): self
    {
        return new self($payload, $this->status, $this->statusSource, $this->contentType, $this->delegates, $payloadParamProvenance, $this->payloadMembers, $this->component, $this->statusOfPayload, $this->statusUnread, transport: $this->transport);
    }

    /**
     * The constructor arguments an object payload was built with, plus the provenance of the ones still to
     * bind. Set once, at the construction site the refiner found.
     *
     * @param  array<string, ParamAccessor>  $payloadParamProvenance
     */
    public function withPayloadMembers(ArrayShapeT $payloadMembers, array $payloadParamProvenance): self
    {
        return new self($this->payload, $this->status, $this->statusSource, $this->contentType, $this->delegates, $payloadParamProvenance, $payloadMembers, $this->component, $this->statusOfPayload, $this->statusUnread, transport: $this->transport);
    }

    /**
     * The pure half of binding one member — the refiner classifies the argument, this applies it:
     * `$literal` pins the member and drops the provenance, `$rehome` carries it one hop out, both null drops
     * it and leaves the member as-is (so a {@see StatusMarkerT} survives for the response seam). An object
     * payload pins into {@see $payloadMembers}, an array-shape payload into the shape itself.
     *
     * `$rendersValue` is the call site's answer to a member the callee could only mark conditional: the
     * argument passed here renders the key, so the member stops being optional. Only ever settles one that
     * way — nothing at a call site can make a member the callee always writes conditional.
     */
    public function bindMember(string $key, ?LiteralT $literal, ?ParamAccessor $rehome, bool $rendersValue = false): self
    {
        $provenance = $this->payloadParamProvenance;
        unset($provenance[$key]);

        $members = $this->payloadMembers;
        if ($members !== null && $rendersValue) {
            $members = self::settleField($members, $key);
        }

        if ($literal !== null && $members !== null) {
            return $this->withPayloadMembers(self::replaceFieldType($members, $key, $literal), $provenance);
        }

        if ($literal !== null && $this->payload instanceof ArrayShapeT) {
            return $this->withPayload(self::replaceFieldType($this->payload, $key, $literal), $provenance);
        }

        if ($rehome !== null) {
            $provenance[$key] = $rehome;
        }

        return $members === null
            ? $this->withPayload($this->payload, $provenance)
            : $this->withPayloadMembers($members, $provenance);
    }

    /**
     * Drops a constructor argument that this call site didn't supply: it took its default, so it is not a
     * member of this response's body at all. Only object payloads can lose a member this way — an
     * array-shape payload is PHPStan's own account of the body, which stands whatever flowed into it.
     */
    public function withoutMember(string $key): self
    {
        $provenance = $this->payloadParamProvenance;
        unset($provenance[$key]);

        if ($this->payloadMembers === null) {
            return $this->withPayload($this->payload, $provenance);
        }

        return $this->withPayloadMembers(
            $this->payloadMembers->withFields(array_values(array_filter(
                $this->payloadMembers->fields,
                static fn (ArrayShapeField $field): bool => (string) $field->key !== $key,
            ))),
            $provenance,
        );
    }

    /**
     * Marks any member reading the same accessor as the status with a {@see StatusMarkerT} — the
     * call-independent fact that the member echoes the response status — and any member reading the
     * status-text table AT that accessor with a {@see StatusTextMarkerT}, the fact that it is the reason
     * phrase of whatever status the response is sent with. A table read at any other key is left as read.
     *
     * @param  array<string, ParamAccessor>  $payloadParamProvenance  member key → accessor
     * @param  array<string, array{ParamAccessor, ?LiteralT}>  $statusTexts  member key → the accessor the
     *                                                                       table is read at, and the `??` fallback
     */
    public static function fromConstructor(?DType $payload, LiteralT|UnionT|null $status, ?ParamAccessor $statusSource, ?string $contentType, array $payloadParamProvenance, array $statusTexts = []): self
    {
        if ($statusSource !== null && $payload instanceof ArrayShapeT) {
            foreach ($payloadParamProvenance as $key => $accessor) {
                if ($accessor->equals($statusSource)) {
                    $payload = self::replaceFieldType($payload, $key, new StatusMarkerT);
                }
            }
            foreach ($statusTexts as $key => [$accessor, $fallback]) {
                if ($accessor->equals($statusSource)) {
                    $payload = self::replaceFieldType($payload, (string) $key, static fn (DType $read): DType => new StatusTextMarkerT($read, $fallback));
                }
            }
        }

        return new self($payload, $status, $statusSource, $contentType, false, $payloadParamProvenance);
    }

    /**
     * The body as it reads once something AFTER it states the status — a chain's `->setStatusCode()`: a
     * member echoing the status the response was built with no longer echoes the one it is sent with, so
     * each echo widens to what it was read as rather than taking a status it was never given.
     */
    public function withoutStatusEchoes(): self
    {
        $payload = $this->payload instanceof ArrayShapeT
            ? $this->payload->mapFieldTypes(static fn (DType $type): DType => match (true) {
                $type instanceof StatusMarkerT => ScalarT::int(),
                $type instanceof StatusTextMarkerT => $type->type,
                default => $type,
            })
            : $this->payload;
        $members = $this->payloadMembers?->mapFieldTypes(
            static fn (DType $type): DType => $type instanceof StatusMarkerT || $type instanceof StatusTextMarkerT
                ? new UnknownT('echoed a status a later call replaced')
                : $type,
        );

        return new self($payload, $this->status, $this->statusSource, $this->contentType, $this->delegates, $this->payloadParamProvenance, $members, $this->component, $this->statusOfPayload, $this->statusUnread, transport: $this->transport);
    }

    /**
     * Key and optionality preserved; unchanged when the key is absent. A closure is handed the type it replaces.
     *
     * @param  DType|Closure(DType): DType  $type
     */
    private static function replaceFieldType(ArrayShapeT $shape, string $key, DType|Closure $type): ArrayShapeT
    {
        return $shape->mapFieldTypes(
            static fn (DType $current, string|int $fieldKey): DType => (string) $fieldKey !== $key ? $current : ($type instanceof Closure ? $type($current) : $type),
        );
    }

    /** One key's field marked as one the body always carries; type, order and every other field untouched. */
    private static function settleField(ArrayShapeT $shape, string $key): ArrayShapeT
    {
        return $shape->withFields(array_map(
            static fn (ArrayShapeField $field): ArrayShapeField => (string) $field->key === $key
                ? new ArrayShapeField($field->key, $field->type)
                : $field,
            $shape->fields,
        ));
    }

    /**
     * Null when nothing documentable was recovered. An unfolded status or payload becomes an
     * {@see UnknownT} placeholder so the pipeline falls back to the exception's own status hint rather than
     * silently defaulting; the content-type arg appears only when explicitly recovered — unless the member
     * map follows it, which needs the slot held so the map stays fourth.
     *
     * These args are read back by the pipeline, never by PHPStan, so the count here is independent of how
     * many `@template`s `JsonResponse.stub` declares. A {@see $transport} response is emitted as its own
     * class, its status in the same slot.
     */
    public function toClassT(string $fqcn): ?ClassT
    {
        if (! $this->isDocumentable()) {
            return null;
        }

        // The payload deciding its own status is a status that is KNOWN — the payload's — so it says so
        // rather than leaving the slot unknown ({@see PayloadStatusT}).
        $rendersItself = $this->statusOfPayload && $this->payload !== null;
        $decides = $rendersItself && $this->status === null && ! $this->statusUnread;
        $args = [
            $this->payload ?? new UnknownT('payload not folded'),
            $decides ? new PayloadStatusT : $this->status ?? new UnknownT('status not folded'),
        ];
        if ($this->contentType !== null) {
            $args[] = new LiteralT($this->contentType);
        } elseif ($this->payloadMembers !== null) {
            $args[] = new UnknownT('content type not recovered');
        }
        if ($this->payloadMembers !== null) {
            $args[] = $this->payloadMembers;
        }
        if ($rendersItself && ! $decides) {
            $args[] = new PayloadStatusT;
        }

        return new ClassT($this->transport ?? $fqcn, $args);
    }
}
