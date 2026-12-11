import { revalidateTag } from 'next/cache';
import { NextResponse } from 'next/server';

type Entity = { type: string; uuid: string; langcode: string; path?: string };

export async function POST(request: Request) {
  if (request.headers.get('X-HFE-Revalidate-Secret') !== process.env.HFE_REVALIDATE_SECRET) {
    return NextResponse.json({ error: 'Forbidden' }, { status: 403 });
  }
  // Body: {"entities":[{"type":"node","uuid":"…","langcode":"en","path":"/about"}]}.
  const { entities = [] }: { entities?: Entity[] } = await request.json();
  for (const { type, uuid } of entities) {
    // Tag cached loads with `${type}:${uuid}` for every entity they show (the
    // same string as its data-hfe target). Tag listings with the type, and path
    // lookups that found nothing: a new entity or alias may fill them.
    // expire: 0, so the editor sees the saved content on the next visit instead
    // of a stale copy while it revalidates ('max').
    revalidateTag(`${type}:${uuid}`, { expire: 0 });
    revalidateTag(type, { expire: 0 });
  }
  return NextResponse.json({ revalidated: true });
}
