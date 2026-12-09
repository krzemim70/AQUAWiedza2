function parseSegments(version: string): [number, number, number] {
  const cleaned = version.trim().split('-')[0] ?? '';
  const parts = cleaned.split('.').map((part) => {
    const parsed = Number.parseInt(part, 10);
    return Number.isFinite(parsed) && parsed >= 0 ? parsed : 0;
  });

  return [parts[0] ?? 0, parts[1] ?? 0, parts[2] ?? 0];
}

export function isVersionLower(current: string, minimum: string): boolean {
  const [cMajor, cMinor, cPatch] = parseSegments(current);
  const [mMajor, mMinor, mPatch] = parseSegments(minimum);

  if (cMajor !== mMajor) {
    return cMajor < mMajor;
  }
  if (cMinor !== mMinor) {
    return cMinor < mMinor;
  }
  return cPatch < mPatch;
}
