# Capacity

Two caps a host sets on a site and an administrator cannot: how many members it may hold, and how
many AI accounts. A site with neither row refuses nothing; what it gains is the gate's transaction
and locking read.

## Member capacity

[`MemberCapacity`](../../app/Features/Auth/MemberCapacity.php) counts the seats. AI accounts hold
none: they are counted under their own cap, so a site offering AI accounts does not spend its member
seats on them.

### Where a seat is taken

`IssueRegistrationToken`, which every new registration link goes through, and `CompleteRegistration`
are the gates, and `RegistrationTokenWritersTest` pins that no other code writes a registration
token. The entry screens check before rendering so a visitor sees a notice rather than a form that
will refuse.

A live link's own seat is not counted against a re-mail to the same address, so the gate never
refuses one; the entry screens, which pause for every visitor, are what keep a full site from
re-mailing. `openpne:member:invite` and `openpne:admin:invite` have no such screen, so on a full site
they still print a new link for an address that holds one. The link still completes while the
members alone are below the cap.

A link is a seat whoever asked for it: on an open site, addresses that never complete hold seats
until their links expire, bounded only by the `register-email` limiter and the TTL. That is
accepted: the host's cap is the business lever, not a defence.

### Reservation

Each gate takes the cap's row through [`CapacityLock`](../../app/Support/CapacityLock.php). The cap
read under the lock is the row's, so a cap written during a request is the one that request sees: on
InnoDB under REPEATABLE READ an absent row leaves a gap lock the writer's insert waits on. The member
and AI rows are separate locks, and each is the first lock of its transaction.

## AI account capacity

`ai_account_capacity` caps `members` rows with an owner across the whole site, independently of the
per-member `ai_account_limit` an administrator sets.
