<?php

namespace Shared\Support\Http;

use TSF\Http\Middleware;
use TSF\Http\Request;
use TSF\Http\Response;
use TSF\Http\Router;
use TSF\Kernel\Logger;

/**
 * HTTP 服（login / admin 用）。
 *
 * 为什么不用 `TSF\Http\App`：`App::run()` 内部直接 `new \Swoole\Http\Server()`，
 * **不暴露 `set()`**，于是这两项设不了：
 *   - `package_max_length`：`PUT /api/roles/:id` 的存档体
 *   - `buffer_output_size`：`GET /api/game-config` 的 3–4MB 快照（默认 2MB 会被截断）
 *
 * 路由 / Request / Response / 中间件全部复用 TSF 的实现，这里只接管
 * 「Swoole 服务器装配 + 请求生命周期」，约 100 行。
 */
final class HttpServer
{
    private Router $router;

    /** @var list<Middleware> */
    private array $middlewares = [];

    /** 正常响应的后置装饰（CORS 头要加在每条响应上，不只是错误响应） */
    private ?\Closure $after = null;

    public function __construct(
        private string $host,
        private int $port,
        private int $workerNum = 1,
        private int $maxBodyBytes = 8388608,
        private int $outBufferBytes = 16777216,
    ) {
        $this->router = new Router();
    }

    public function get(string $path, \Closure|string $handler): void
    {
        $this->router->get($path, $handler);
    }

    public function post(string $path, \Closure|string $handler): void
    {
        $this->router->post($path, $handler);
    }

    public function put(string $path, \Closure|string $handler): void
    {
        $this->router->put($path, $handler);
    }

    public function delete(string $path, \Closure|string $handler): void
    {
        $this->router->delete($path, $handler);
    }

    public function use(Middleware $mw): void
    {
        $this->middlewares[] = $mw;
    }

    public function after(\Closure $fn): void
    {
        $this->after = $fn;
    }

    public function run(): void
    {
        $server = new \Swoole\Http\Server($this->host, $this->port);
        $server->set([
            "worker_num" => $this->workerNum,
            "max_request" => 0,
            "package_max_length" => $this->maxBodyBytes,
            "buffer_output_size" => $this->outBufferBytes,
            "log_level" => 4,
            "enable_static_handler" => false,
        ]);

        $router = $this->router;
        $middlewares = $this->middlewares;
        $afterFn = $this->after;

        $server->on("request", function (\Swoole\Http\Request $req, \Swoole\Http\Response $res) use ($router, $middlewares, $afterFn): void {
            $started = microtime(true);
            $path = (string) ($req->server["request_uri"] ?? "/");
            $queryPos = strpos($path, "?");
            if ($queryPos !== false) {
                $path = substr($path, 0, $queryPos);
            }
            $method = (string) ($req->server["request_method"] ?? "GET");

            $headers = is_array($req->header) ? $req->header : [];
            $query = is_array($req->get) ? $req->get : [];
            $post = is_array($req->post) ? $req->post : [];
            $raw = (string) $req->rawContent();

            $request = new Request(
                $method,
                $path,
                $query,
                $post,
                $headers,
                $raw,
                [],
                (string) ($req->server["remote_addr"] ?? "")
            );

            $resp = new Response(500, ["content-type" => "application/json; charset=utf-8"], "{\"code\":50000,\"message\":\"internal error\",\"data\":null}");
            try {
                $hit = null;
                foreach ($middlewares as $mw) {
                    $short = $mw->handle($request);
                    if ($short !== null) {
                        $hit = $short;
                        break;
                    }
                }
                if ($hit !== null) {
                    $resp = $hit;
                } else {
                    $resp = $router->dispatch($request);
                }
            } catch (\Throwable $e) {
                Logger::error("http handler threw", [
                    "path" => $path,
                    "err" => $e->getMessage(),
                ]);
            }

            $out = $resp;
            if ($afterFn !== null) {
                $out = $afterFn($resp);
            }

            $res->status($out->status);
            foreach ($out->headers as $hk => $hv) {
                $res->header($hk, $hv);
            }
            $res->end($out->body);

            $ms = (microtime(true) - $started) * 1000.0;
            if ($ms > 200.0) {
                Logger::warn("slow http", ["path" => $path, "ms" => (int) $ms]);
            }
        });

        Logger::info("http listen", ["host" => $this->host, "port" => $this->port]);
        $server->start();
    }
}
