/** `YYYY-MM-DD` in the user's own timezone (`toISOString` would give the UTC day). */
function isoDay(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function defaultFrom(daysBack = 90): string {
  const date = new Date();
  date.setDate(date.getDate() - daysBack);
  return isoDay(date);
}

export function defaultTo(): string {
  return isoDay(new Date());
}

export function inRange(iso: string | null, from: string, to: string): boolean {
  if (!iso) {
    return false;
  }
  const time = new Date(iso).getTime();
  const fromTime = new Date(from + 'T00:00:00').getTime();
  const toTime = new Date(to + 'T23:59:59').getTime();
  return time >= fromTime && time <= toTime;
}

/** Buckets arbitrary dated items into weekly totals between `from` and `to`, inclusive. */
export function bucketByWeek<T>(
  items: T[],
  getDate: (item: T) => string | null,
  from: string,
  to: string,
  aggregate: (bucketItems: T[]) => number = (bucketItems) => bucketItems.length,
): { label: string; value: number }[] {
  const start = new Date(from + 'T00:00:00');
  const end = new Date(to + 'T23:59:59');
  const buckets: { label: string; value: number }[] = [];

  const cursor = new Date(start);
  while (cursor <= end) {
    const weekEnd = new Date(cursor);
    weekEnd.setDate(weekEnd.getDate() + 6);
    weekEnd.setHours(23, 59, 59, 999);
    const boundedEnd = weekEnd < end ? weekEnd : end;

    const inBucket = items.filter((item) => {
      const iso = getDate(item);
      if (!iso) return false;
      const time = new Date(iso).getTime();
      return time >= cursor.getTime() && time <= boundedEnd.getTime();
    });

    buckets.push({
      label: cursor.toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }),
      value: aggregate(inBucket),
    });

    cursor.setDate(cursor.getDate() + 7);
  }

  return buckets;
}

/** Buckets arbitrary dated items into totals for the last `months` calendar months, ending with the current month. */
export function bucketByMonth<T>(
  items: T[],
  getDate: (item: T) => string | null,
  months = 6,
  aggregate: (bucketItems: T[]) => number = (bucketItems) => bucketItems.length,
): { label: string; value: number }[] {
  const buckets: { label: string; value: number }[] = [];
  const today = new Date();

  for (let offset = months - 1; offset >= 0; offset--) {
    const monthStart = new Date(today.getFullYear(), today.getMonth() - offset, 1);
    const monthEnd = new Date(today.getFullYear(), today.getMonth() - offset + 1, 0, 23, 59, 59, 999);

    const inBucket = items.filter((item) => {
      const iso = getDate(item);
      if (!iso) return false;
      const time = new Date(iso).getTime();
      return time >= monthStart.getTime() && time <= monthEnd.getTime();
    });

    buckets.push({
      label: monthStart.toLocaleDateString('en-IN', { month: 'short' }),
      value: aggregate(inBucket),
    });
  }

  return buckets;
}
