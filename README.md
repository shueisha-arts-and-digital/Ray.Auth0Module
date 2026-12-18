# Ray.Auth0Module

## Installation

### Composer install

    $ composer require ray/auth0-module

### Module install

```php
use Ray\Di\AbstractModule;
use Ray\Auth0Module\Auth0Module;

class AppModule extends AbstractModule
{
    protected function configure()
    {
        $this->install(new Auth0Module([
            'domain' => getenv('AUTH0_DOMAIN'),
            'clientId' => getenv('AUTH0_MANAGEMENT_CLIENT_ID'),
            'clientSecret' => getenv('AUTH0_MANAGEMENT_CLIENT_SECRET'),
            'audience' => [getenv('AUTH0_AUDIENCE')],
        ]));
    }
}
```

> **Note:** `cookieSecret`（`AUTH0_MANAGEMENT_COOKIE_SECRET`）は不要になりました。本モジュールは Auth0-PHP SDK の `api` / `management` / `none` strategy を使用しており、暗号化セッション Cookie の読み書きは行いません。既存の設定に `cookieSecret` が含まれていても無視されるだけで実害はありません。

## Configuration

| キー | 必須 | 使われる箇所 | 説明 |
|---|---|---|---|
| `domain` | ○ | Management / Auth / Authentication | Auth0 テナントのドメインです。`example.auth0.com`、`https://example.auth0.com`、`example.auth0.com/` のいずれの書式でも、Management 用にはホスト名へ正規化します。ポートは指定できません（`InvalidConfiguration` になります）。 |
| `clientId` | ○ | Management / Authentication | Management API を呼び出す M2M アプリケーションの Client ID です。 |
| `clientSecret` | ○ | Management / Authentication | 同じく Client Secret です。 |
| `audience` | ○ | Auth | `Auth::verifyToken()` で、アクセストークンの `aud` を検証するための値です。**Management では使いません。** |
| `customDomain` | | Auth / Authentication | カスタムドメインを使う場合に指定します（任意）。`Auth` はトークンの issuer の検証と JWKS の取得に、`Authentication` は要求先 URL に使います。**Management では使いません。** |
| `tokenCache` | | Management / Auth | `Psr\Cache\CacheItemPoolInterface` の実装です（任意）。 |
| `httpClient` | | Management / Auth / Authentication | `Psr\Http\Client\ClientInterface` の実装です（任意）。指定すると `timeout` / `connectTimeout` より優先します。 |
| `timeout` | | Management / Auth / Authentication | 応答を待つ時間の上限（秒）です（任意）。 |
| `connectTimeout` | | Management / Auth / Authentication | 接続を待つ時間の上限（秒）です（任意）。 |
| `maxRetries` | | Management | 5xx / 408 / 429 の応答を自動で再試行する回数です（任意、SDK の既定は 2）。 |

### `audience` について

config の `audience` は、媒体が Auth0 に登録した自前の API の識別子です。
受け取ったユーザーのアクセストークンを検証するために使います。
Management API 用のトークンを取得するときの audience は `https://{domain}/api/v2/` に決まっており、SDK が自動で補います。
そのため、config の `audience` は Management には渡しません。

### `tokenCache` について

`tokenCache` を渡すと、Management API 用のアクセストークンをキャッシュに保存し、有効期限まで使い回します。
渡さない場合、トークンは `Management` のインスタンス内にだけ保持されます。
`Management` は SINGLETON で束縛しているため、1 プロセス（1 リクエスト）の中では 1 回だけ取得します。
リクエストをまたいで使い回すには、APCu や Redis などの PSR-6 実装を渡してください。

> [!WARNING]
> auth0-php 9.x（9.6.0 で確認）は、キャッシュから読んだトークンの有効期限を「読んだ時点から 24 時間後」とみなし、それまでキャッシュを見直しません。
> 影響が出るまでの時間は、インスタンスの使用時間ではなく、キャッシュから読んだトークンの残りの有効期間で決まります。
> キャッシュの有効期間はトークンの失効の 10 秒前までのため、失効間際のトークンを読むと、数十秒で終わる処理でも途中から失敗することがあります。
> Web のリクエストのように短い処理では起きにくいものの、ゼロではありません。
> バッチや常駐プロセスなど時間のかかる処理では、`tokenCache` を渡さない設定で `Management` を使ってください（トークンはインスタンスの中で期限どおりに更新されます）。

同じプールは `Auth` にも渡り、`Auth::verifyToken()` が取得する JWKS のキャッシュにも使われます。
キーは別々なので衝突しません。

### `timeout` / `connectTimeout` について

SDK が自動で用意する HTTP クライアントにはタイムアウトがないため、Auth0 が応答しないとワーカーが解放されなくなることがあります。
`timeout` か `connectTimeout` を指定すると、本モジュールがタイムアウト付きの Guzzle クライアントを作り、次のすべての通信に使います。

- Management API の呼び出しと、そのためのトークンの取得
- `Authentication` の呼び出し
- `Auth::verifyToken()` での JWKS の取得

config に `httpClient`（PSR-18 のクライアント）を指定した場合は、`Management` / `Auth` / `Authentication` のいずれもそちらを優先します。

> [!NOTE]
> auth0-php 9.x の `ManagementClientOptions` にも `timeout` がありますが、Wrapper が HTTP クライアントを独自の実装で包むため効きません（警告が出て無視されます）。
> また、トークンの取得にも適用されません。
> そのため本モジュールでは、タイムアウトを HTTP クライアント自体に設定しています。

### 例外

`domain` / `clientId` / `clientSecret` が欠けている、空文字である、文字列でない場合や、`tokenCache` が PSR-6 の実装でない場合、`httpClient` が PSR-18 の実装でない場合、`timeout` / `connectTimeout` が正の数でない場合、`maxRetries` が 0 以上の整数でない場合、`domain` にポートが含まれる場合は、`Management` の生成時に `Ray\Auth0Module\Exception\InvalidConfiguration`（`InvalidArgumentException` の派生）が投げられます。

## Usage

```php
use Auth0\SDK\API\Management\Management;
use Auth0\SDK\API\Management\Users\Requests\CreateUserRequestContent;
use BEAR\Resource\ResourceObject;

class User extends ResourceObject
{
    public function __construct(
        private Management $management,
    ) {
    }

    public function onPost(string $email, string $name, string $initialPassword) : static
    {
        // 4xx / 5xx の応答は Auth0ApiException になります
        $user = $this->management->users->create(new CreateUserRequestContent([
            'connection' => 'Username-Password-Authentication',
            'email' => $email,
            'emailVerified' => true,
            'name' => $name,
            'password' => $initialPassword,
        ]));

        $this->body = ['user_id' => $user?->getUserId()];

        return $this;
    }
}
```

See more at https://github.com/auth0/Auth0-PHP

## Upgrading from 3.x to 6.0.0

3.x から移行する場合は、次の 4.0.0 / 5.0.0 の変更に対応してから、[Upgrading from 5.x to 6.0.0](#upgrading-from-5x-to-600) の手順を進めてください。

| 変更 | 入った版 | 対応 |
|---|---|---|
| `ManagementClientInject` / `AuthenticationClientInject` トレイトの削除 | 4.0.0 | コンストラクタ注入に書き換えます（下記 1.）。 |
| Doctrine アノテーション（`@Auth0Config` など）の廃止 | 4.0.0 | `#[Auth0Config('config')]` などのアトリビュートで書きます。 |
| PHP 8.2 以上が必須 | 4.0.0 | PHP を 8.2 以上にします。 |
| `Auth` / `Authentication` が用途別の strategy を使用 | 5.0.0 | `cookieSecret` が不要になりました。config に残っていても無視されます。 |

### 1. `ManagementClientInject` をコンストラクタ注入に書き換えます

トレイトは削除されました。
`Management` はコンストラクタで受け取ってください。
型は 6.0.0 の `Auth0\SDK\API\Management\Management` です。

```diff
-use Auth0\SDK\API\Management;
-use Ray\Auth0Module\Provider\ManagementClientInject;
+use Auth0\SDK\API\Management\Management;

 final class UserManager
 {
-    use ManagementClientInject;
+    public function __construct(
+        private readonly Management $managementClient,
+    ) {
+    }
```

### 2. （任意）HTTP クライアントのタイムアウトを config で設定します

3.x で、タイムアウト付きの HTTP クライアントを渡すために `Management` / `Authentication` の束縛を独自 Provider で上書きしていた場合は、その Provider を削除し、config に `timeout` / `connectTimeout` を指定してください。

```diff
 $config = [
     'domain' => getenv('AUTH0_DOMAIN'),
     // ...
+    'timeout' => 10,
+    'connectTimeout' => 3,
 ];
```

```diff
 $this->install(new Auth0Module($config));
-$this->bind(Management::class)->toProvider(Auth0ManagementProvider::class);
-$this->bind(Authentication::class)->toProvider(Auth0AuthenticationProvider::class);
```

auth0-php 9.x の `Management` は `SdkConfiguration` からは作れないため、3.x の形の独自 Provider はそのままでは動きません。
HTTP クライアントをタイムアウト以外の目的で差し替える場合は、config の `httpClient` に PSR-18 のクライアントを指定してください（`Management` / `Auth` / `Authentication` のすべてに使われます）。

## Upgrading from 5.x to 6.0.0

6.0.0 は auth0/auth0-php 9.x に対応しました。
ユーザーの操作処理（ユーザーの作成・更新・ロール変更・無効化、ログイン時のプロフィール取得）が依存している Management クラスの仕様が変わったため、ray/auth0-module から受け取るインスタンスの型宣言と、当該処理のコードに変更が必要になりました。
ログインやトークンの検証（`AuthInterface`）、モジュールの設定は従来どおりです。

### 1. 型宣言を変更します

注入する `Management` の型が変わりました。

```diff
-use Auth0\SDK\API\Management;
+use Auth0\SDK\API\Management\Management;
```

`Auth0\SDK\API\Management`（旧クラス）での型宣言は、束縛がないため注入できません。

### 2. Management API の呼び出しを書き換えます

| 項目 | 5.x（auth0-php 8.x） | 6.0.0（auth0-php 9.x） |
|---|---|---|
| リソースの指定 | メソッド呼び出し `$mgmt->users()` | プロパティ `$mgmt->users` |
| 一覧取得 | `getAll()` | `list()` |
| リクエストの渡し方 | 連想配列（snake_case のキー） | 型付きオブジェクト（例: `new CreateUserRequestContent([...])`、camelCase のキー） |
| 戻り値 | PSR-7 の `ResponseInterface` | 型付きの PHP オブジェクト（例: `$user->getEmail()`） |
| 戻り値の処理 | `HttpResponse::decodeContent()` で配列に変換 | 変換は不要（`decodeContent()` に渡すと失敗します） |
| 成否の判定 | `HttpResponse::wasSuccessful()` で確認 | 4xx / 5xx で例外が投げられます |
| エラー時の例外 | 利用側で独自に投げる | `Auth0ApiException`（API のエラー応答）、`Auth0Exception`（SDK・通信のエラー） |
| ページネーション | `page` / `per_page` を指定して手動でループ | `Pager` が自動でページを送ります |

> [!WARNING]
> `users->list()` / `roles->list()` / `users->roles->list()` などの一覧取得では、`includeTotals` に `true` を指定してください。
> 指定しないと、Auth0 API は要素の配列だけを返します。
> 一方、SDK は `{"users": [...]}` や `{"roles": [...]}` の形の応答を前提に読み取るため、例外にならずに **0 件** として扱われます（auth0-php 9.6.0 / 9.8.0 で確認しました）。
>
> ```php
> use Auth0\SDK\API\Management\Users\Requests\ListUsersRequestParameters;
>
> foreach ($this->management->users->list(new ListUsersRequestParameters([
>     'includeTotals' => true,
>     'perPage' => 50,
> ])) as $user) {
>     // ...
> }
> ```

> [!NOTE]
> `Pager` をそのまま `foreach` すると、空のページが返るまで次のページを要求し続けます。
> 絞り込み検索の先頭ページだけが必要な場合は、`getPages()` の最初のページで打ち切ってください。
> また、Auth0 のユーザー検索（`users->list()`）で取得できるのは、ページを送っても最大 1,000 件までです。
> それを超える件数を列挙する場合は、Management API の `jobs->usersExports` によるエクスポートを使ってください。

> [!NOTE]
> 9.x の Management は、5xx / 408 / 429 の応答を既定で最大 2 回まで自動で再試行します。
> テストで HTTP 応答をモックする場合は、`new Management($token, $domain, ['client' => $mockClient, 'maxRetries' => 0])` のように再試行を止めないと、積んだ応答の順序がずれます。

### 3. Management が読まなくなった config キーを確認します

Management が読むのは `domain` / `clientId` / `clientSecret` / `tokenCache` / `timeout` / `connectTimeout` / `maxRetries` だけになりました。
次のキーは Management では無視されます。
ただし `audience` と `customDomain` は `Auth` / `Authentication` で従来どおり使われるため、**config から削除しないでください。**

- `audience`: Management API 用の audience は `https://{domain}/api/v2/` に固定されます。
- `customDomain`: Management API の呼び出しは常に `domain` に対して行います。
- その他の `SdkConfiguration` 用のキー（`strategy` など）

`domain` は、スキーム付き・末尾スラッシュ付きでもホスト名に正規化するため、書式の変更は不要です。

### 4. 例外の型の変化を確認します

| 場面 | 5.x | 6.0.0 |
|---|---|---|
| config の値が欠けている・不正 | `Auth0\SDK\Exception\ConfigurationException` | `Ray\Auth0Module\Exception\InvalidConfiguration`（`InvalidArgumentException` の派生） |
| Management API 用トークンの取得に失敗 | — | `RuntimeException`（`Auth0Exception` にはなりません） |
| API のエラー応答（4xx / 5xx） | 例外にならず、`ResponseInterface` で返る | `Auth0ApiException` |

### 5. Management のスコープが SINGLETON になりました

`Management` は SINGLETON で束縛されるようになり、注入箇所が複数あっても同じインスタンスが渡されます。
これにより、Management API 用のトークンは 1 プロセスで 1 回だけ取得されます。
インスタンスに状態を持たせる使い方をしている場合は注意してください。

### 6. （任意）`tokenCache` を設定します

リクエストをまたいでトークンを使い回すには、config に `tokenCache`（PSR-6）を追加します。
詳しくは「`tokenCache` について」を参照してください。
