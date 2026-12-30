<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Analysis;

use Docuccino\Core\Inference\ComponentDeclaration;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\VoidT;
use Docuccino\Inference\PhpStan\Support\PlainContent;
use PhpParser\Node;

/**
 * The rules {@see ResponseShapeRefiner} applies to the several responses one return can be sent as — an
 * application-written `toResponse()` answering a guard arm beside the framework's rendering — held apart
 * from the scope-driven walk so they read (and test) without an analyser. The invariant: a subset of the
 * responses is never published as the whole, so one arm nothing could read loses them all.
 *
 * @phpstan-import-type PeeledChain from FluentResponseChain
 *
 * @internal
 */
final class ResponseArms
{
    /**
     * A shape with a fluent chain's statements laid over it. A status stated on the wire beats whatever the
     * receiver carried — it is the last thing that ran — and so does it beat what the body echoed of the
     * old one ({@see RefinedResponse::withoutStatusEchoes()}); a body set or touched replaces the one it was
     * built with. A receiver that recovers nothing still leaves a chain worth reporting, but a shape saying
     * nothing at all is not a response.
     *
     * @param  PeeledChain  $chain
     */
    public static function laid(RefinedResponse $refined, array $chain, bool $plain = false): ?RefinedResponse
    {
        $built = $refined;
        if ($chain['body'] !== null) {
            $refined = $refined->withBody($chain['body']);
        } elseif ($chain['bodyUnknown']) {
            $refined = $refined->withUnreadBody();
        }
        if ($chain['contentType'] !== null || $chain['contentTypeUnknown']) {
            $refined = $refined->withContentType($chain['contentType']);
        }
        if ($chain['status'] !== null || $chain['statusUnknown']) {
            $refined = $refined->withoutStatusEchoes();
        }
        if ($chain['status'] !== null) {
            $refined = $refined->withBoundStatus($chain['status']);
        } elseif ($chain['statusUnknown']) {
            // Stated and unread: it replaced whatever the receiver carried, so neither can stand.
            $refined = $refined->withUnreadStatus();
        }

        $refined = $refined->isDocumentable() ? $refined : null;

        return $plain && $refined !== null ? self::plain($refined, $built->payload, $chain['contentTypeUnknown']) : $refined;
    }

    /** Laravel's plain response, never JSON for want of a label: an unread one is any at all, the default Symfony's. */
    private static function plain(RefinedResponse $sent, ?DType $built, bool $unread): RefinedResponse
    {
        if ($sent->contentType === null && ! $sent->payload instanceof VoidT) {
            $sent = $sent->withContentType(match (true) {
                $unread, $built === null => PlainContent::ANY_MEDIA_TYPE,
                $built instanceof VoidT => PlainContent::DEFAULT_MEDIA_TYPE,
                default => null,
            });
        }

        return PlainContent::isJsonText($sent->payload, $sent->contentType) ? $sent->withUnreadBody() : $sent;
    }

    /**
     * The chain over every arm, or null when it leaves any of them saying nothing.
     *
     * @param  non-empty-list<RefinedResponse>  $arms
     * @param  PeeledChain  $chain
     * @return non-empty-list<RefinedResponse>|null
     */
    public static function allLaid(array $arms, array $chain, bool $plain = false): ?array
    {
        $laid = [];
        foreach ($arms as $arm) {
            $each = self::laid($arm, $chain, $plain);
            if ($each === null) {
                return null;
            }
            $laid[] = $each;
        }

        return $laid;
    }

    /**
     * The responses a method's returns were read as, or null unless EVERY one was read to a response: a
     * return nothing could read, or one handing the response to the framework, leaves the rest a subset.
     *
     * @param  list<RefinedResponse|null>  $read
     * @return non-empty-list<RefinedResponse>|null
     */
    public static function whole(array $read): ?array
    {
        $arms = [];
        foreach ($read as $arm) {
            if ($arm === null || $arm->delegates) {
                return null;
            }
            $arms[] = $arm;
        }

        return $arms === [] ? null : $arms;
    }

    /**
     * The one shape a caller that can carry only one takes: an override with several arms has none.
     *
     * @param  non-empty-list<RefinedResponse>|null  $arms
     */
    public static function single(?array $arms): ?RefinedResponse
    {
        return $arms !== null && count($arms) === 1 ? $arms[0] : null;
    }

    /**
     * The response type each arm is published as; an override that could not be read in full widens to
     * the bare response its method declares — vague, but a description of what is sent.
     *
     * @param  non-empty-list<RefinedResponse>|null  $arms
     * @return non-empty-list<ClassT>
     */
    public static function types(?array $arms, string $responseFqcn): array
    {
        $types = [];
        foreach ($arms ?? [] as $arm) {
            $types[] = $arm->toClassT($responseFqcn) ?? new ClassT($responseFqcn);
        }

        return $types === [] ? [new ClassT($responseFqcn)] : $types;
    }

    /**
     * What a harvested return site is published as, one entry per arm: a delegating arm is the framework's
     * answer (no body of ours), and nothing recovered keeps the type the analyser resolved.
     *
     * @param  list<RefinedResponse>|null  $arms
     * @return non-empty-list<array{type: DType, component: ComponentDeclaration|null}>
     */
    public static function sites(?array $arms, ClassT $resolved, string $responseFqcn): array
    {
        $sites = [];
        foreach ($arms ?? [] as $arm) {
            $sites[] = $arm->delegates
                ? ['type' => new VoidT, 'component' => null]
                : ['type' => $arm->toClassT($responseFqcn) ?? $resolved, 'component' => $arm->component];
        }

        return $sites === [] ? [['type' => $resolved, 'component' => null]] : $sites;
    }

    /**
     * Whether a static call is `parent::toResponse(…)` written in the class whose override is being read —
     * the framework (or a parent override) rendering the object that override renders. A class written
     * anywhere else calling its own parent is about its own object, and is not this.
     */
    public static function isParentRendering(Node\Expr\StaticCall $call, ?string $scopeClass, ?string $overrideClass): bool
    {
        return $overrideClass !== null
            && $scopeClass === $overrideClass
            && $call->class instanceof Node\Name
            && $call->class->toLowerString() === 'parent'
            && $call->name instanceof Node\Identifier
            && $call->name->toLowerString() === strtolower(ResponsableRendering::TO_RESPONSE);
    }
}
