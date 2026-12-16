<?php

/**
 * Minimal stand-ins for the graphql-php AST nodes and Lighthouse's
 * StartExecution event: the listener only reads public properties, so this is
 * enough to test it without a (dev) dependency. Each class is declared only
 * when the real one is absent.
 */

namespace GraphQL\Language\AST {
    if (! class_exists(Node::class)) {
        abstract class Node
        {
            public function __construct(array $vars = [])
            {
                foreach ($vars as $key => $value) {
                    $this->{$key} = $value;
                }
            }
        }

        class DocumentNode extends Node
        {
            public $definitions = [];
        }

        class OperationDefinitionNode extends Node
        {
            public $operation;

            public $selectionSet;
        }

        class FragmentDefinitionNode extends Node {}

        class SelectionSetNode extends Node
        {
            public $selections = [];
        }

        class FieldNode extends Node
        {
            public $name;
        }

        class FragmentSpreadNode extends Node {}

        class NameNode extends Node
        {
            public $value;
        }
    }
}

namespace Nuwave\Lighthouse\Events {
    if (! class_exists(StartExecution::class)) {
        class StartExecution
        {
            public $query;

            public $operationName;
        }
    }
}
