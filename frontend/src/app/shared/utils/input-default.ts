/**
 * Input transform for components that are also routed. With `withComponentInputBinding()` the router
 * sets every input the route does not provide to `undefined`, which would erase the declared default.
 */
export function orDefault<T>(fallback: T): (value: T | undefined) => T {
  return (value) => (value === undefined ? fallback : value);
}
