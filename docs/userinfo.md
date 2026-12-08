# User profiles

Public ID lookups return UserName and leave FirstName, LastName and EMail empty.
Authenticated token lookups return the owner's private profile; invalid/expired sessions are rejected.
The legacy Products field is always an empty array for compatibility. No product assignments exist.
Account edits use the authenticated session user, not a user ID supplied by the caller.
