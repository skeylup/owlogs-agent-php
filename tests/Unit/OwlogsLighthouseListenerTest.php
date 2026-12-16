<?php

declare(strict_types=1);

use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\NameNode;
use GraphQL\Language\AST\NodeList;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\AST\SelectionSetNode;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Request;
use Nuwave\Lighthouse\Events\StartExecution;
use Skeylup\OwlogsAgent\GraphQL\OwlogsLighthouseListener;
use Skeylup\OwlogsAgent\OwlogsAgentServiceProvider;
use Skeylup\OwlogsAgent\Tests\Support\Context;

/*
 * nuwave/lighthouse is not a (dev) dependency: the stubs stand in for the event
 * and the AST nodes, and are skipped when the real classes are installed.
 */
require_once __DIR__.'/../Fixtures/Lighthouse/stubs.php';

beforeEach(function (): void {
    foreach (['graphql_label', 'graphql_operations', 'route_action', 'uri'] as $key) {
        Context::forgetHidden($key);
    }
    Request::swap(HttpRequest::create('/graphql', 'POST'));
});

/**
 * Build a StartExecution without touching its (version-specific) constructor —
 * the listener only reads `query` and `operationName`.
 *
 * @param  list<string>|null  $fields  null builds a document without any operation
 */
function makeStartExecution(string $type, ?array $fields, ?string $operationName = null): StartExecution
{
    $selections = array_map(
        fn (string $name) => new FieldNode(['name' => new NameNode(['value' => $name])]),
        $fields ?? [],
    );
    $list = fn (array $items) => class_exists(NodeList::class) ? new NodeList($items) : $items;

    $definition = $fields === null
        ? new FragmentDefinitionNode([])
        : new OperationDefinitionNode([
            'operation' => $type,
            'selectionSet' => new SelectionSetNode(['selections' => $list([new FragmentSpreadNode([]), ...$selections])]),
        ]);

    $event = (new ReflectionClass(StartExecution::class))->newInstanceWithoutConstructor();
    $reflection = new ReflectionObject($event);
    $reflection->getProperty('query')->setValue($event, new DocumentNode(['definitions' => $list([$definition])]));
    $reflection->getProperty('operationName')->setValue($event, $operationName);

    return $event;
}

it('rewrites the URI from the operation type and client operation name', function (): void {
    (new OwlogsLighthouseListener)->handle(makeStartExecution('mutation', ['createReport'], 'FooBar'));

    expect(Context::getHidden('uri'))->toBe('POST /graphql — mutation FooBar')
        ->and(Context::getHidden('route_action'))->toBe('mutation FooBar');
});

it('falls back to root field names when the operation is anonymous, capped at five', function (): void {
    (new OwlogsLighthouseListener)->handle(
        makeStartExecution('query', ['a', 'b', 'c', 'd', 'e', 'f', 'g'])
    );

    expect(Context::getHidden('route_action'))->toBe('query a, b, c, d, e')
        ->and(Context::getHidden('graphql_operations')[0]['root_fields'])->toBe(['a', 'b', 'c', 'd', 'e']);
});

it('labels a document without any operation definition without failing', function (): void {
    (new OwlogsLighthouseListener)->handle(makeStartExecution('query', null));

    expect(Context::getHidden('route_action'))->toBe('operation');
});

it('ignores introspection queries when ignore_introspection is on', function (): void {
    config(['owlogs.graphql.ignore_introspection' => true]);

    (new OwlogsLighthouseListener)->handle(makeStartExecution('query', ['__schema'], 'IntrospectionQuery'));

    expect(Context::getHidden('uri'))->toBeNull()
        ->and(Context::getHidden('graphql_operations'))->toBeNull();
});

it('keeps introspection queries when ignore_introspection is off', function (): void {
    config(['owlogs.graphql.ignore_introspection' => false]);

    (new OwlogsLighthouseListener)->handle(makeStartExecution('query', ['__schema']));

    expect(Context::getHidden('route_action'))->toBe('query __schema');
});

it('keeps the first operation in the URI but stores batched operations, at most ten', function (): void {
    $listener = new OwlogsLighthouseListener;

    $listener->handle(makeStartExecution('mutation', ['createReport'], 'CreateReport'));
    foreach (range(1, 14) as $i) {
        $listener->handle(makeStartExecution('query', ['reports'], "List{$i}"));
    }

    $operations = Context::getHidden('graphql_operations');

    expect(Context::getHidden('route_action'))->toBe('mutation CreateReport')
        ->and($operations)->toHaveCount(10)
        ->and($operations[1]['name'])->toBe('List1');
});

it('adds a timeline row only when auto_log.graphql_operation is on', function (): void {
    Bus::fake();
    $listener = new OwlogsLighthouseListener;

    config(['owlogs.auto_log.graphql_operation' => false]);
    $listener->handle(makeStartExecution('query', ['me'], 'Quiet'));
    expect(flushedRows('graphql.operation'))->toBe([]);

    config(['owlogs.auto_log.graphql_operation' => true]);
    $listener->handle(makeStartExecution('query', ['me'], 'Loud'));
    $rows = flushedRows('graphql.operation');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['message'])->toBe('graphql.operation: query Loud')
        ->and(json_decode($rows[0]['context'], true)['root_fields'])->toBe(['me']);
});

it('is wired on StartExecution only while the hook is enabled', function (): void {
    $register = fn () => (new ReflectionMethod(OwlogsAgentServiceProvider::class, 'registerGraphqlHook'))
        ->invoke(new OwlogsAgentServiceProvider(app()));

    Event::forget(StartExecution::class);

    foreach (['owlogs.graphql.enabled', 'owlogs.enabled'] as $switch) {
        config([$switch => false]);
        $register();
        event(makeStartExecution('query', ['me'], 'Ignored'));
        expect(Context::getHidden('route_action'))->toBeNull();
        config([$switch => true]);
    }

    $register();
    event(makeStartExecution('query', ['me'], 'Wired'));

    expect(Context::getHidden('route_action'))->toBe('query Wired');
});
