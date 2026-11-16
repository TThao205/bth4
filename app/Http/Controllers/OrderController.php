<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\ProductServiceClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use UnexpectedValueException;

class OrderController extends Controller
{
    protected ProductServiceClient $productService;

    public function __construct(ProductServiceClient $productService)
    {
        $this->productService = $productService;
    }

    // =========================================
    // 1. GET /api/orders
    // Lấy danh sách tất cả đơn hàng
    // =========================================
    public function index()
    {
        $orders = Order::with('items')
            ->latest()
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $orders
        ], 200);
    }

    // =========================================
    // 2. GET /api/orders/{id}
    // Lấy thông tin chi tiết một đơn hàng
    // =========================================
    public function show($id)
    {
        $order = Order::with('items')->find($id);

        if (!$order) {
            return response()->json([
                'status' => 'error',
                'message' => 'Không tìm thấy đơn hàng'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $order
        ], 200);
    }

    // =========================================
    // 3. POST /api/orders
    // Tạo đơn hàng mới và kiểm tra tồn kho
    // =========================================
    public function store(Request $request)
    {
        // Kiểm tra dữ liệu đầu vào
        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'required|email|max:255',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        $preparedItems = [];

        // Lấy thông tin sản phẩm từ Product Service
        foreach ($validated['items'] as $item) {

            try {
                $product = $this->productService->findById(
                    (int) $item['product_id']
                );

            } catch (ConnectionException $e) {

                return response()->json([
                    'status' => 'error',
                    'message' => 'Không thể kết nối Product Service'
                ], 503);

            } catch (RequestException | UnexpectedValueException $e) {

                return response()->json([
                    'status' => 'error',
                    'message' => 'Product Service trả về dữ liệu lỗi'
                ], 502);
            }

            // Kiểm tra sản phẩm có tồn tại không
            if (!$product) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Sản phẩm ID ' .
                        $item['product_id'] . ' không tồn tại'
                ], 422);
            }

            // Kiểm tra dữ liệu nhận được từ Product Service
            if (
                !isset(
                    $product['id'],
                    $product['name'],
                    $product['price'],
                    $product['quantity']
                ) ||
                !is_numeric($product['price']) ||
                !is_numeric($product['quantity'])
            ) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Thông tin sản phẩm không hợp lệ'
                ], 502);
            }

            $requestedQuantity = (int) $item['quantity'];
            $availableQuantity = (int) $product['quantity'];

            // Kiểm tra tồn kho
            if ($availableQuantity < $requestedQuantity) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Sản phẩm không đủ số lượng tồn kho',
                    'product_name' => $product['name'],
                    'available_quantity' => $availableQuantity,
                    'requested_quantity' => $requestedQuantity
                ], 422);
            }

            // Lấy giá từ Product Service
            $unitPrice = (float) $product['price'];

            $totalPrice = round(
                $unitPrice * $requestedQuantity,
                2
            );

            // Chuẩn bị dữ liệu chi tiết đơn hàng
            $preparedItems[] = [
                'product_id' => $product['id'],
                'product_name' => $product['name'],
                'quantity' => $requestedQuantity,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
            ];
        }

        // Tính tổng tiền đơn hàng
        $totalAmount = round(
            array_sum(
                array_column($preparedItems, 'total_price')
            ),
            2
        );

        // Lưu đơn hàng và chi tiết vào database
        $order = DB::transaction(function () use (
            $validated,
            $preparedItems,
            $totalAmount
        ) {
            $order = Order::create([
                'customer_name' => $validated['customer_name'],
                'customer_email' => $validated['customer_email'],
                'total_amount' => $totalAmount,
                'status' => 'pending',
            ]);

            foreach ($preparedItems as $item) {
                $order->items()->create($item);
            }

            return $order->load('items');
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Tạo đơn hàng thành công',
            'data' => $order
        ], 201);
    }

    // =========================================
    // 4. PUT /api/orders/{id}
    // Cập nhật trạng thái đơn hàng
    // =========================================
    public function update(Request $request, $id)
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'status' => 'error',
                'message' => 'Không tìm thấy đơn hàng'
            ], 404);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,completed,cancelled',
        ]);

        $order->update([
            'status' => $validated['status']
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Cập nhật trạng thái đơn hàng thành công',
            'data' => $order
        ], 200);
    }

    // =========================================
    // 5. DELETE /api/orders/{id}
    // Xóa đơn hàng
    // =========================================
    public function destroy($id)
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'status' => 'error',
                'message' => 'Không tìm thấy đơn hàng'
            ], 404);
        }

        // Các chi tiết đơn hàng được xóa theo khóa ngoại
        $order->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Xóa đơn hàng thành công'
        ], 200);
    }
}