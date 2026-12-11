**What changes, and why**

**How it was checked**

- [ ] `make ci` is green
- [ ] Tests cover the change
- [ ] An entity change comes with its migration (`make api-migration`)
- [ ] A new `/api/web` route has its `#[OA\Response]` and `make api-openapi` was run
- [ ] `CHANGELOG.md` has a line when users can see the change
