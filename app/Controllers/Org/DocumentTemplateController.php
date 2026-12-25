<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\DocumentTemplate;
use App\Services\Audit;
use App\Services\DocMarkdown;
use App\Services\Documents;

/** Reusable document templates (/documents/templates). Managing them requires documents.edit. */
final class DocumentTemplateController extends Controller
{
    private function find(int $id): array
    {
        $tpl = DocumentTemplate::find($id);
        if (!$tpl) {
            throw new HttpException(404, 'Template not found.');
        }
        return $tpl;
    }

    private function validated(Request $request): array
    {
        $data = Validator::validate($request->all(), [
            'name' => 'required|max:190', 'category' => 'nullable|max:80', 'body' => 'required|max:' . Documents::MAX_BODY,
        ], ['body' => 'Template text']);
        $data['body'] = str_replace("\r\n", "\n", (string) $data['body']);
        return $data;
    }

    public function index(Request $request): Response
    {
        Auth::authorize('documents.edit');
        $templates = DocumentTemplate::query('t')->select('t.*', 'u.name AS creator_name')->join('LEFT JOIN users u ON u.id = t.created_by')
            ->search(['t.name', 't.category'], $request->str('q'))->orderBy('t.name')->limit(500)->get();
        $existing = array_map('mb_strtolower', array_column(DocumentTemplate::query()->select('name')->get(), 'name'));
        return $this->view('org/documents/templates', [
            'title' => 'Document templates', 'templates' => $templates, 'request' => $request, 'existing' => $existing,
        ]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('documents.edit');
        return $this->view('org/documents/template_form', ['title' => 'New template', 'tpl' => ['name' => '', 'category' => '', 'body' => '']]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('documents.edit');
        $data = $this->validated($request);
        $id = DocumentTemplate::create($data + ['created_by' => Auth::id()]);
        Audit::log('document_template.created', 'document_template', $id, $data['name']);
        return $this->redirect('/documents/templates', 'Template "' . $data['name'] . '" created.');
    }

    /** One-click: add a starter template (Service Agreement, Booking Confirmation, NDA). */
    public function starter(Request $request): Response
    {
        Auth::authorize('documents.edit');
        $key = $request->str('key');
        if (!isset(Documents::STARTERS[$key])) {
            throw new HttpException(422, 'Unknown starter template.');
        }
        [$name, $category, $body] = Documents::STARTERS[$key];
        $id = DocumentTemplate::create(['name' => $name, 'category' => $category, 'body' => $body, 'created_by' => Auth::id()]);
        Audit::log('document_template.created', 'document_template', $id, $name . ' (starter)');
        if ($request->bool('use') && can('documents.create')) {
            return $this->redirect('/documents/create?template_id=' . $id, 'Template "' . $name . '" added.');
        }
        return $this->redirect('/documents/templates', 'Template "' . $name . '" added. Edit it to match your business.');
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('documents.edit');
        $tpl = $this->find($id);
        return $this->view('org/documents/template_form', ['title' => 'Edit template', 'tpl' => $tpl, 'preview' => DocMarkdown::render((string) $tpl['body'], true)]);
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('documents.edit');
        $before = $this->find($id);
        $data = $this->validated($request);
        DocumentTemplate::update($id, $data);
        Audit::log('document_template.updated', 'document_template', $id, $data['name'], $before['name'] !== $data['name'] ? ['name' => ['from' => $before['name'], 'to' => $data['name']]] : []);
        return $this->redirect('/documents/templates', 'Template updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('documents.edit');
        $tpl = $this->find($id);
        DocumentTemplate::delete($id); // documents keep their own copy of the text (template_id is set to NULL)
        Audit::log('document_template.deleted', 'document_template', $id, $tpl['name']);
        return $this->redirect('/documents/templates', 'Template "' . $tpl['name'] . '" deleted.');
    }
}
