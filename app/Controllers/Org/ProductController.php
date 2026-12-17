<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\Validator;
use App\Models\Product;
use App\Services\Audit;

/** Products & services catalogue (used for lead interest, routing rules and deals). */
final class ProductController extends Controller
{
    private const RULES = [
        'name' => 'required|max:190', 'sku' => 'nullable|max:80', 'category' => 'nullable|max:120',
        'price' => 'nullable|numeric', 'description' => 'nullable|max:5000', 'is_active' => 'nullable|boolean',
    ];

    public function index(Request $request): Response
    {
        Auth::authorize('products.view');
        $q = Product::query('r')->select('r.*',
            '(SELECT COUNT(*) FROM leads l WHERE l.product_id = r.id AND l.deleted_at IS NULL) AS leads_count',
            "(SELECT COUNT(*) FROM deals d WHERE d.product_id = r.id AND d.deleted_at IS NULL AND d.status = 'won') AS won_count")
            ->search(['r.name', 'r.sku', 'r.category'], $request->str('q'));
        if ($request->str('category') !== '') {
            $q->where('r.category', $request->str('category'));
        }
        if ($request->str('status') === 'active') {
            $q->where('r.is_active', 1);
        } elseif ($request->str('status') === 'inactive') {
            $q->where('r.is_active', 0);
        }
        $cats = DB::column("SELECT DISTINCT category FROM products WHERE organization_id = ? AND category IS NOT NULL AND category <> '' ORDER BY category", [Tenant::id()]);
        return $this->view('org/products/index', ['title' => 'Products & Services', 'p' => $q->orderBy('r.name')->paginate(max(1, $request->int('page', 1)), 50), 'cats' => $cats, 'request' => $request]);
    }

    private function data(Request $request): array
    {
        $d = Validator::validate($request->all(), self::RULES);
        $d['is_active'] = $request->bool('is_active') ? 1 : 0;
        return $d;
    }

    public function store(Request $request): Response
    {
        Auth::authorize('products.create');
        $id = Product::create($this->data($request));
        Audit::log('product.created', 'product', $id, $request->str('name'));
        return $this->done($request, 'Product saved.', '/products');
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('products.edit');
        $before = Product::find($id) ?? throw new HttpException(404, 'Product not found.');
        Product::update($id, $this->data($request));
        Audit::log('product.updated', 'product', $id, $before['name'], Audit::diff($before, Product::find($id)));
        return $this->done($request, 'Product updated.', '/products');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('products.delete');
        $p = Product::find($id) ?? throw new HttpException(404, 'Product not found.');
        Product::delete($id);
        Audit::log('product.deleted', 'product', $id, $p['name']);
        return $this->done($request, 'Product deleted.', '/products');
    }
}
