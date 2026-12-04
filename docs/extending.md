# Extending Mago

How another module builds on Mago without editing it, and what Mago promises not to break.

## What is `@api`

A class or interface marked `@api` in its docblock is a contract for other modules. Everything else
(`Model`, `Service`, `Controller`, `Block`, templates, JS modules, CSS class names) is internal and can
change in any release.

Today the PHP contracts are the interfaces under `Api/`, including:

| Contract | Use it for |
| --- | --- |
| `Api\ChatServiceInterface` | Ask the assistant from code, for example a workflow action calling `processMessage()` with a null conversation id |
| `Api\ConversationRepositoryInterface` | Read and write conversations and messages, scoped to an admin user |
| `Api\Tool\*`, `Api\Skill\*` | Add tools and skills, see [building-a-tool.md](building-a-tool.md) and [skills-architecture.md](skills-architecture.md) |
| `Api\Config\RepositoryInterface`, `Api\Privacy\*`, `Api\Command\*` | Configuration, privacy classes, slash commands |

Some methods on an `@api` interface are marked as the confirmation card's own protocol. They are
frozen with the rest, but you should not call them from another module. The docblock of the interface
says which.

## Versioning promise

Mago follows semantic versioning for `@api` code:

- A patch or minor release does not remove or change the signature of an `@api` method, and does not
  change what it documents.
- A minor release may add methods to an interface only when the change is documented, because a class
  implementing the interface must then add them. Prefer *calling* `@api` interfaces over implementing
  them.
- A method is deprecated with `@deprecated` and a `@see` to its replacement, and stays for at least
  one minor release. Removal happens in a major release.
- Anything not marked `@api` carries no promise.

## Plugin or seam

| You want to... | Use |
| --- | --- |
| Observe something (log it, measure it, react after it) | A Magento plugin. Mago does not promise to keep an internal method's shape, so keep the plugin tolerant |
| Change behaviour, or enforce a rule that must hold (who may act on a conversation, what goes in the prompt) | An `@api` seam: an interface Mago calls and you register with in `di.xml` |

If the behaviour you need has no seam, open an issue instead of plugging an internal class: a plugin
on a private detail breaks silently, a seam breaks loudly and is covered by a test.
