<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Network\NetworkDiagram;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NetworkDiagramController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly NetworkDiagram $diagram) {}

    public function index(Request $request): Response
    {
        return Inertia::render('admin/NetworkDiagram', $this->diagram->build($this->actor($request)));
    }
}
