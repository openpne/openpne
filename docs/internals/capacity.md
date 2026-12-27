# Capacity

Two caps a host sets on a site and an administrator cannot: how many members it may hold, and how
many AI accounts, written by `php artisan openpne:capacity`
([`CapacityCommand`](../../app/Console/Commands/CapacityCommand.php)). A site with neither row
refuses nothing; what it gains is the gate's transaction and locking read.

## Member capacity

A seat is a member who is not an AI account, or a registration link still inside its TTL;
[`MemberCapacity`](../../app/Features/Auth/MemberCapacity.php) counts them. AI accounts hold none:
they are counted under their own cap, so a site offering AI accounts does not spend its member seats
on them.

### Where a seat is taken

`IssueRegistrationToken`, which every new registration link goes through, `CompleteRegistration` and `RegisterWithoutEmail`
are the gates; `RegistrationTokenWritersTest` fails on a static `RegistrationToken` write outside the
first. The entry screens check before rendering so a visitor sees a notice rather than a form that
will refuse.

A live link's own seat is not counted against a re-mail to the same address, so the gate never
refuses one; on a full site, the screens that issue links pause for every visitor instead.
`openpne:member:invite` and `openpne:admin:invite` have no such screen, so on a full site they still
print a new link for an address that holds one. The link still completes while the
members alone are below the cap.

A link is a seat whoever asked for it: on an open site, addresses that never complete hold seats
until their links expire or an administrator revokes them, bounded by the `register-email` limiter
and the TTL. A member's [invite link](security.md#invite-links) opens the same way in on a site where
only members invite, and stopping it frees the seats it holds. That is accepted: the host's cap is the business lever, not a defence.

A person who registers [without an address](security.md#registering-without-an-address) held no seat until then, so live links count
against them (`reserveUninvited()`), and the seat of someone invited by mail stays theirs.

A visitor who finds the site full can ask for more seats. The administrators' address is mailed, and on a site that sends no mail
each administrator gets a row in the notifications, one until they read it.

### Reservation

Each gate takes the cap's row through [`CapacityLock`](../../app/Support/CapacityLock.php). The cap
read under the lock is the row's, so a cap written during a request is the one that request sees: on
InnoDB under REPEATABLE READ an absent row leaves a gap lock the writer's insert waits on. The member
and AI rows are separate locks, and each is the first lock of its transaction.

## AI account capacity

`ai_account_capacity` caps `members` rows with an owner across the whole site, independently of the
per-member `ai_account_limit` an administrator sets.
