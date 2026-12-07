import { revalidateTag } from 'next/cache';
import { NextResponse } from 'next/server';

export async function POST(request: Request) {
  if (request.headers.get('X-HFE-Revalidate-Secret') !== process.env.HFE_REVALIDATE_SECRET) {
    return NextResponse.json({ error: 'Forbidden' }, { status: 403 });
  }
  // Body: {"entities":[{"type":"node","uuid":"…","langcode":"en","path":"/about"}]}.
  // Tag your fetches with 'drupal' (or per uuid) and refresh them here, or call
  // revalidatePath(entity.path) for entities that carry a path.
  // expire: 0, so the editor sees the saved content on the next visit instead
  // of a stale copy while it revalidates ('max').
  revalidateTag('drupal', { expire: 0 });
  return NextResponse.json({ revalidated: true });
}
