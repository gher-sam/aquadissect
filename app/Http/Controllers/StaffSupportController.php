<?php

namespace App\Http\Controllers;

use App\Services\StaffSupport;
use Illuminate\Http\Request;

class StaffSupportController extends Controller
{
    public function destinations(Request $request, StaffSupport $support)
    {
        $data = $request->validate(['category' => 'required|in:academic,technical,account']);
        return response()->json(['destinations' => $support->destinations($request->user(), $data['category'])]);
    }

    public function index(Request $request, StaffSupport $support)
    {
        $page = $support->visible($request->user())->with('requester', 'section', 'instructor')
            ->orderByDesc('updated_at')->orderByDesc('id')->simplePaginate(15);
        return response()->json(['threads' => $page->getCollection()->map($support->card(...)), 'more' => $page->hasMorePages()]);
    }

    public function show(Request $request, int $thread, StaffSupport $support)
    {
        $item = $support->visible($request->user())->findOrFail($thread);
        $page = $item->messages()->latest('id')->simplePaginate(30);
        $messages = $page->getCollection()->reverse()->values()->map(fn ($m) => [
            'mine' => $m->author_id === $request->user()->id, 'role' => $m->author_role,
            'message' => $m->body, 'at' => $m->created_at->toIso8601String(),
        ]);
        return response()->json(['thread' => $support->card($item), 'messages' => $messages, 'older' => $page->hasMorePages()]);
    }

    public function store(Request $request, StaffSupport $support)
    {
        $data = $request->validate(['category' => 'required|in:academic,technical,account', 'destination' => 'required|string|max:80',
            'message' => 'required|string|max:2000', 'requestId' => 'required|uuid']);
        $thread = $support->create($request->user(), $data);
        return response()->json(['id' => $thread->id]);
    }

    public function reply(Request $request, int $thread, StaffSupport $support)
    {
        $data = $request->validate(['message' => 'required|string|max:2000', 'requestId' => 'required|uuid']);
        $support->reply($request->user(), $thread, $data);
        return response()->noContent();
    }

    public function status(Request $request, int $thread, StaffSupport $support)
    {
        $data = $request->validate(['closed' => 'required|boolean']);
        $support->setClosed($request->user(), $thread, (bool) $data['closed']);
        return response()->noContent();
    }
}
