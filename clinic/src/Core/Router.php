<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * Route table + matcher: method AND path. Unknown path -> 404, known path with another method -> 405 + Allow.
 * HEAD is answered by the GET route. Patterns: /patients/{id:int}, /x/{slug} ({name} = one segment, no slash).
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /** @param array{0:class-string,1:string} $handler */
    public function add(string $method, string $pattern, array $handler): Route
    {
        $parts = preg_split('/(\{[a-z_]+(?::(?:int|slug))?\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        $regex = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $regex .= preg_quote($part, '~');
                continue;
            }
            preg_match('/\{([a-z_]+)(?::(int|slug))?\}/', $part, $m);
            $re = match ($m[2] ?? '') {
                'int' => '[0-9]{1,18}',
                'slug' => '[a-z0-9-]{1,64}',
                default => '[^/]+',
            };
            $regex .= '(?P<' . $m[1] . '>' . $re . ')';
        }
        $regex = '~^' . $regex . '$~Du';
        $route = new Route(strtoupper($method), $pattern, $handler, $regex);
        $this->routes[] = $route;
        return $route;
    }

    public function get(string $p, array $h): Route
    {
        return $this->add('GET', $p, $h);
    }

    public function post(string $p, array $h): Route
    {
        return $this->add('POST', $p, $h);
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * @return array{route:?Route, allowed:list<string>}  route null => 404 when allowed is empty, 405 otherwise
     */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        $lookup = $method === 'HEAD' ? 'GET' : $method;
        foreach ($this->routes as $r) {
            if (!preg_match($r->regex, $path, $m)) {
                continue;
            }
            $allowed[] = $r->method;
            if ($r->method === $lookup) {
                $found = clone $r;
                $found->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                return ['route' => $found, 'allowed' => []];
            }
        }
        if ($allowed !== []) {
            if (in_array('GET', $allowed, true)) {
                $allowed[] = 'HEAD';
            }
            $allowed[] = 'OPTIONS';
        }
        return ['route' => null, 'allowed' => array_values(array_unique($allowed))];
    }
}
