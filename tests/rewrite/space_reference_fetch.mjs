// The checked-out Space build uses a relative API origin. Its server-side metadata loader
// needs the disposable API origin because Node fetch has no browser document base URL.
const origin = new URL(process.env.PLANE_TEST_REFERENCE_ORIGIN);
if (origin.hostname !== "127.0.0.1" || origin.protocol !== "http:") throw new Error("Expected the loopback fixture");
const fetchResource = globalThis.fetch;
globalThis.fetch = (input, options) => {
  if (typeof input === "string" && /^\/api\/public\/anchor\/[\w-]+\/meta\/$/u.test(input)) {
    return fetchResource(new URL(input,origin), options);
  }
  return fetchResource(input, options);
};
