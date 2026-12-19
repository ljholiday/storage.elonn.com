# Storage Service Contract

The authenticated `POST /storage/call` endpoint returns a canonical Dataset.
`storage.resource.metadata` returns metadata for the requested Resource.

The separate `POST /storage/resource-transfer` endpoint accepts a signed
Conductor request. It opens the Resource named in the delivery selection and
streams its stored bytes. The selection includes the Resource, Relationship,
Object, member, authorizing Service, requested method and optional byte range.
Conductor handles the authority decision before requesting bytes.

Storage supports full and single-range responses, including suffix ranges,
and headers-only requests. Byte delivery does not change Resource identity,
contents, or integrity metadata.

Storage independently checks that the authorizing Service created the Resource or
has a grant to authorize its delivery. The authenticated creating Service can set
or revoke that grant through `POST /resources/{id}/delivery-authority`, supplying
`authorizing_service` and a Boolean `allowed`. The grant applies to the one
Resource identity. Conductor still obtains a separate decision for the member and
Relationship on each request.
