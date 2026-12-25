<?php
namespace ProcessWire;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/AppApiHelper.php';

use \Firebase\JWT\JWT;
use Firebase\JWT\Key;

class Auth extends WireData {
	const graceCacheNamespace = 'AppApiRefreshGrace';

	protected $apikey = false;
	protected $application = false;

	// Only needed for logging:
	protected $tokenId = false;

	protected function getApiKeyHeader(){
		$headers = AppApiHelper::getRequestHeaders();

		if(!empty($headers['X-API-KEY'])){
			return $headers['X-API-KEY'];
		}

		if(!empty($headers['X_API_KEY'])){
			return $headers['X_API_KEY'];
		}

		if($_GET && isset($_GET['api_key'])){
			return $_GET['api_key'];
		}

		return null;
	}

	public function ___initApikey() {
		$apiKey = $this->getApiKeyHeader();

		if (!empty($apiKey)) {
			try {
				// Get apikey-object:
				$apiKeyString = $this->sanitizer->text($apiKey);

				$db = $this->wire('database');
				$query = $db->prepare('SELECT * FROM ' . AppApi::tableApikeys . ' WHERE `key`=:key;');
				$query->closeCursor();

				$query->execute([
					':key' => $apiKeyString
				]);
				$queueRaw = $query->fetch(\PDO::FETCH_ASSOC);
				$this->apikey = new Apikey($queueRaw);

				// Get application from apikey:
				$query = $db->prepare('SELECT * FROM ' . AppApi::tableApplications . ' WHERE `id`=:id;');
				$query->closeCursor();

				$query->execute([
					':id' => $this->apikey->getApplicationID()
				]);
				$queueRaw = $query->fetch(\PDO::FETCH_ASSOC);
				$this->application = new Application($queueRaw);
			} catch (\Throwable $e) {
			}
		} else {
			try {
				// Get default application that handles requests without an apikey:
				$db = $this->wire('database');
				$query = $db->prepare('SELECT * FROM ' . AppApi::tableApplications . ' WHERE `default_application`=true;');
				$query->closeCursor();
				$query->execute();
				$queueRaw = $query->fetch(\PDO::FETCH_ASSOC);
				if (!$queueRaw || !is_array($queueRaw)) {
					throw new \Exception('No default application set.');
				}
				$this->application = new Application($queueRaw);
			} catch (\Throwable $e) {
			}
		}
	}

	public function getApplication() {
		return $this->application;
	}

	public function isApikeyValid() {
		return ($this->apikey instanceof Apikey && $this->apikey->isAccessible() && $this->application instanceof Application) || ($this->apikey === false && $this->application instanceof Application);
	}

	public function getApikeyLog() {
		if (!$this->isApikeyValid() || !($this->apikey instanceof Apikey)) {
			return 'Apikey-ID: NONE';
		}
		return 'Apikey-ID: ' . $this->apikey->getID();
	}

	public function getApplicationLog() {
		if (!$this->application) {
			return 'Application-ID: NONE';
		}
		return 'Application-ID: ' . $this->application->getID();
	}

	protected function ___createSingleJWTToken($args = []) {
		if ($this->wire('user')->isGuest()) {
			throw new AuthException('User is not logged in', 401, ['errorcode' => 'user_not_logged_in']);
		}

		$apptoken = new Apptoken($this->application->getID());
		$apptoken->setUser($this->wire('user'));
		$apptoken->setExpirationTime(time() + $this->application->getExpiresIn());

		$tokenArgs = [];
		session_regenerate_id(true);
		$sessionName = session_name();
		$sid = $this->wire('input')->cookie($sessionName);
		if (is_string($sid) && strlen($sid) > 0) {
			$tokenArgs['sid'] = $sid;
		}

		$wiresChallengeWert = $this->wire('input')->cookie($sessionName . '_challenge');
		if (is_string($wiresChallengeWert) && strlen($wiresChallengeWert) > 0) {
			$tokenArgs['sid_challenge'] = $wiresChallengeWert;
		}

		$tokenArgs = array_merge($tokenArgs, $args);

		$jwt = $apptoken->getJWT($this->application->getTokenSecret(), $tokenArgs);

		$apptoken->save();

		return $jwt;
	}

	public function ___doCurrentUser($data) {
		return [
			'id' => wire('user')->id,
			'name' => wire('user')->name,
			'loggedIn' => wire('user')->isLoggedIn()
		];
	}

	/**
	 * Builds the selector to look up a user by login name or email address from a sanitized value.
	 * Email addresses with internationalized domain names (and UTF-8 local parts) are allowed,
	 * like in ProcessWire's email inputfield.
	 *
	 * @param string $field "name" or "email"
	 * @param mixed $value Raw value from the request
	 *
	 * @return string|null Selector, or null if the value is not valid after sanitizing
	 */
	public static function getLoginUserSelector($field, $value) {
		if (!is_string($value) || $value === '') {
			return null;
		}

		$sanitizer = wire('sanitizer');
		if ($field === 'email') {
			$value = $sanitizer->email($value, ['allowIDN' => 2]);
		} elseif ($field === 'name') {
			$value = $sanitizer->pageNameUTF8($value);
		} else {
			return null;
		}

		if (!is_string($value) || $value === '') {
			return null;
		}

		return $field . '=' . $sanitizer->selectorValue($value);
	}

	public function ___doLogin($data) {
		if ($this->isSettingActive('reject_query_credentials')) {
			$data = self::withoutQueryCredentials($data, is_array($_GET) ? $_GET : [], $this->getRequestBodyParams());
		}

		$access = $this->getLogintype($data);
		$loggedIn = false;
		$user = null;
		$password = null;
		// Name that was tried, used to throttle attempts for accounts that do not exist:
		$attemptedName = null;
		$accessMethod = $access['method'];
		$allowedLoginTypes = $this->application->getLogintype();
		$params = (object)$access['params'];

		if (
			in_array($accessMethod, ['username-password', 'any-password']) &&
			in_array('logintypeUsernamePassword', $allowedLoginTypes)
		) {
			// Get login params (strings and numbers; anything else counts as a failed attempt)
			$username = self::getStringParam($params, 'username');
			$password = self::getStringParam($params, 'password');

			if (!empty($username)) {
				$attemptedName = $username;
				$selector = self::getLoginUserSelector('name', $username);
				if ($selector !== null) {
					$user = $this->wire('users')->get($selector);
				}
			}
		}

		if (
			(!$user || !$user->id) &&
			in_array($accessMethod, ['email-password', 'any-password']) &&
			in_array('logintypeEmailPassword', $allowedLoginTypes)
		) {
			// Get login params (strings and numbers; anything else counts as a failed attempt)
			$email = isset($params->email) ? self::getStringParam($params, 'email') : self::getStringParam($params, 'username');
			$password = self::getStringParam($params, 'password');

			if (!empty($email)) {
				if ($attemptedName === null) {
					$attemptedName = $email;
				}
				$selector = self::getLoginUserSelector('email', $email);
				if ($selector !== null) {
					$user = $this->wire('users')->get($selector);
				}
			}
		}

		// Accounts that may not log in (e.g. unpublished) get one throwaway password hash comparison like
		// unknown accounts, and count for the throttle under their account name like active accounts,
		// so neither the answer nor the time it takes reveals them.
		$inactiveUser = null;
		if ($user && $user->id && !$this->isUserAllowed($user)) {
			$inactiveUser = $user;
			$user = null;
		}

		// SessionLoginThrottle only loads itself for form posts. Load it explicitly so that
		// JSON bodies and the Authorization header are throttled as well.
		$this->loadLoginThrottle();

		// Known and unknown accounts take the same path (throttle and one password hash comparison),
		// and every failure ends in the same response, so the answer does not reveal whether an account exists.
		// A password that is not a non-empty string or number never matches, but still counts for the throttle.
		try {
			if ($user && $user->id && !empty($password)) {
				$loggedIn = $this->wire('session')->login($user->name, $password);
			} elseif ($user && $user->id) {
				$this->failLoginAttempt($user->name, '');
			} elseif ($inactiveUser) {
				// Session::loginFailure() is called as in Session::login() for accounts that may not log in:
				$this->failLoginAttempt($inactiveUser->name, (string) $password, 'Login not allowed');
			} elseif ($attemptedName !== null) {
				$this->failLoginAttempt($attemptedName, (string) $password);
			}
		} catch (SessionLoginThrottleException $e) {
			if ($this->isSettingActive('throttle_error')) {
				throw new AuthException('Too many login attempts. Please try again later.', 429, ['errorcode' => 'too_many_requests']);
			}
			$loggedIn = false;
		}

		if ($loggedIn) {
			if ($this->application->getAuthtype() === Application::authtypeSession) {
				return [
					'success' => true,
					'username' => $this->wire('user')->name
				];
			}
			if ($this->application->getAuthtype() === Application::authtypeSingleJWT) {
				return [
					'jwt' => $this->createSingleJWTToken(),
					'username' => $this->wire('user')->name
				];
			}
			if ($this->application->getAuthtype() === Application::authtypeDoubleJWT) {
				return [
					'refresh_token' => $this->createRefreshToken(),
					'username' => $this->wire('user')->name
				];
			}
		}

		throw new AuthException('Login not successful', 401, ['errorcode' => 'login_not_successful']);
	}

	/**
	 * Loads ProcessWire's SessionLoginThrottle module if it is installed. Its autoload condition
	 * only matches form posts, so without this, logins with a JSON body or an Authorization header
	 * would not be throttled.
	 */
	protected function loadLoginThrottle() {
		$modules = $this->wire('modules');
		if ($modules->isInstalled('SessionLoginThrottle')) {
			$modules->get('SessionLoginThrottle');
		}
	}

	/**
	 * Returns a login value as a string. Numbers (e.g. from a JSON body) are converted,
	 * anything else (arrays, objects, booleans, null) gives null.
	 *
	 * @param mixed $value
	 *
	 * @return string|null
	 */
	protected static function credentialToString($value) {
		if (is_string($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return (string) $value;
		}
		return null;
	}

	/**
	 * Returns a login parameter as a string (see credentialToString()), or null.
	 *
	 * @param object $params
	 * @param string $key
	 *
	 * @return string|null
	 */
	protected static function getStringParam($params, $key) {
		return isset($params->{$key}) ? self::credentialToString($params->{$key}) : null;
	}

	/**
	 * Checks whether the request data contains a password. Strings and numbers must not be empty.
	 * Other values (arrays, objects, booleans, null) count as submitted and fail later, so that
	 * they take the same path as a wrong password.
	 *
	 * @param mixed $data Request data
	 *
	 * @return boolean
	 */
	protected static function isPasswordSubmitted($data) {
		if (!is_object($data) || !property_exists($data, 'password')) {
			return false;
		}
		$password = self::credentialToString($data->password);
		if ($password !== null) {
			return !empty($password);
		}
		return true;
	}

	/**
	 * Handles a login attempt that cannot succeed (no matching account, or no usable password) like a failed password check: the attempt counts for the login throttle (which may throw
	 * a SessionLoginThrottleException), and the password is compared against a throwaway hash so
	 * that the request takes about as long as a wrong password for an existing account.
	 *
	 * @param string $attemptedName Account name, or login name or email address from the request
	 * @param string $password
	 * @param string $failureReason If set, Session::loginFailure() is called with this reason (as Session::login() does)
	 */
	protected function ___failLoginAttempt($attemptedName, $password, $failureReason = '') {
		$session = $this->wire('session');
		$name = $this->wire('sanitizer')->pageNameUTF8((string) $attemptedName);
		if (strlen($name) && !$session->allowLoginAttempt($name)) {
			if ($failureReason !== '') {
				$session->loginFailure($name, 'Blocked login attempt');
			}
			return;
		}

		$this->getComparisonPassword()->matches((string) $password);

		if ($failureReason !== '') {
			$session->loginFailure($name, $failureReason);
		}
	}

	/**
	 * Returns the throwaway password that failed login attempts are compared against.
	 *
	 * @return Password
	 */
	protected function ___getComparisonPassword() {
		return $this->wire(new Password());
	}

	protected function ___createRefreshToken($args = []) {
		if ($this->wire('user')->isGuest()) {
			throw new AuthException('user is not logged in', 401, ['errorcode' => 'user_not_logged_in']);
		}

		$apptoken = new Apptoken($this->application->getID());
		$apptoken->setUser($this->wire('user'));
		$apptoken->setExpirationTime(time() + $this->application->getExpiresIn()); // Refreshtoken is valid for 30 days

		$jwt = $apptoken->getJWT($this->application->getTokenSecret(), $args);

		if (!$apptoken->save()) {
			throw new InternalServererrorException('Token could not be saved', 500);
		}

		return $jwt;
	}

	public function ___getAccessToken() {
		if ($this->application->getAuthtype() !== Application::authtypeDoubleJWT) {
			throw new AuthException('Your api-key does not support double-jwt authentication.', 400, ['errorcode' => 'invalid_authentication_type']);
		}

		$tokenString = $this->getBearerToken();
		if ($tokenString === null || !is_string($tokenString) || empty($tokenString)) {
			throw new AuthException('No valid refreshtoken found.', 400, ['errorcode' => 'no_valid_refreshtoken_found']);
		}

		// throws exception if token is invalid:
		$token = JWT::decode($tokenString, new Key($this->application->getTokenSecret(), 'HS256'));
		if (!is_object($token)) {
			throw new AuthException('Invalid Token', 400, ['errorcode' => 'invalid_token']);
		}

		$user = $this->wire('users')->get('id=' . $this->wire('sanitizer')->int($token->sub));
		if (!($user instanceof User) || !$user->id) {
			throw new AuthException('Invalid User', 400, ['errorcode' => 'invalid_user']);
		}

		$refreshtokenFromDB = $this->findApptoken($token->jti ?? null);
		if (!$refreshtokenFromDB instanceof Apptoken || !$refreshtokenFromDB->isValid()) {
			throw new AuthException('Invalid Token', 400, ['errorcode' => 'invalid_token']);
		}

		if ($user->isGuest() || $refreshtokenFromDB->getUser()->id !== $user->id) {
			throw new AuthException('Invalid User', 400, ['errorcode' => 'invalid_user']);
		}

		// Accounts that may not log in any more (e.g. unpublished) cannot renew their access token:
		if (!$this->isUserAllowed($user)) {
			throw new AuthException('Invalid Token', 400, ['errorcode' => 'invalid_token']);
		}

		if (!$refreshtokenFromDB->isAccessible()) {
			throw new RefreshtokenExpiredException();
		}

		if (!$refreshtokenFromDB->matchesWithJWT($token)) {
			if (!$this->isReplacedWithinGracePeriod($refreshtokenFromDB, $token)) {
				throw new RefreshtokenExpiredException();
			}

			// The refresh token was replaced moments ago (e.g. the answer got lost and the client retries):
			// answer with a new access token and the current refresh token, without renewing anything.
			return [
				'access_token' => $this->createAccessTokenJWT($user, [
					'rtkn' => $refreshtokenFromDB->getTokenID()
				]),
				'refresh_token' => $refreshtokenFromDB->getJWT($this->application->getTokenSecret())
			];
		}

		$accesstoken = $this->createAccessTokenJWT($user, [
			'rtkn' => $refreshtokenFromDB->getTokenID()
		]);

		$previousExpirationTime = $refreshtokenFromDB->getExpirationTime();
		$refreshtokenFromDB->setExpirationTime(time() + $this->application->getExpiresIn()); // Refreshtoken is valid for 30 days
		$refreshtokenFromDB->setLastUsed(time());
		if (!$refreshtokenFromDB->save()) {
			throw new InternalServererrorException('Token could not be saved', 500);
		}
		$this->rememberReplacedRefreshtoken($refreshtokenFromDB, $previousExpirationTime);

		return [
			'access_token' => $accesstoken,
			'refresh_token' => $refreshtokenFromDB->getJWT($this->application->getTokenSecret())
		];
	}

	protected function ___createAccessTokenJWT(User $user, $args = []) {
		if ($user->isGuest()) {
			throw new AuthException('user is not logged in', 401, ['errorcode' => 'user_not_logged_in']);
		}

		$apptoken = new Apptoken($this->application->getID());
		$apptoken->setUser($user);
		$apptoken->setExpirationTime(time() + $this->wire('config')->sessionExpireSeconds);

		$tokenArgs = [];
		session_regenerate_id(true);
		$sessionName = session_name();
		$wiresWert = $this->wire('input')->cookie($sessionName);
		if (is_string($wiresWert) && strlen($wiresWert) > 0) {
			$tokenArgs['sid'] = $wiresWert;
		}

		$wiresChallengeWert = $this->wire('input')->cookie($sessionName . '_challenge');
		if (is_string($wiresChallengeWert) && strlen($wiresChallengeWert) > 0) {
			$tokenArgs['sid_challenge'] = $wiresChallengeWert;
		}

		$tokenArgs = array_merge($tokenArgs, $args);

		$jwt = $apptoken->getJWT($this->application->getAccesstokenSecret(), $tokenArgs);

		return $jwt;
	}

	public function ___doLogout() {
		// The logout route does not authenticate before the logout, so that an expired access token can still
		// end its session. Authenticate here (as before) for hooks and the log, but never let it stop the logout:
		try {
			$this->handleAuthentication();
		} catch (\Throwable $e) {
		}

		// Remove Refresh-Token if Double-JWT:
		try {
			if ($this->application->getAuthtype() === Application::authtypeDoubleJWT) {
				$tokenString = $this->getBearerToken();
				if ($tokenString === null || !is_string($tokenString) || empty($tokenString)) {
					return false;
				}

				// throws exception if token is invalid:
				try {
					$secret = $this->application->getAccesstokenSecret();

					$token = JWT::decode($tokenString, new Key($secret, 'HS256'));
				} catch (\Firebase\JWT\ExpiredException $e) {
					// The signature has been verified before the expiration time is checked.
					// An expired access token still ends the session of its refresh token.
					$token = $e->getPayload();
				} catch (\Firebase\JWT\BeforeValidException $e) {
					throw new AccesstokenNotBeforeException();
				} catch (\Throwable $e) {
					throw new AccesstokenInvalidException();
				}

				if (!is_object($token)) {
					throw new AccesstokenInvalidException();
				}

				$userid = $this->wire('sanitizer')->int($token->sub);
				if (empty($userid) || $userid < 1) {
					throw new AccesstokenInvalidException();
				}

				$user = $this->wire('users')->get('id=' . $userid);
				if (!($user instanceof User) || !$user->id) {
					throw new AccesstokenInvalidException();
				}

				// Get Refreshtoken that was used to generate this accesstoken:
				$refreshtokenFromDB = $this->findApptoken($token->rtkn ?? null);
				if (!$refreshtokenFromDB instanceof Apptoken || !$refreshtokenFromDB->isValid()) {
					throw new AccesstokenInvalidException();
				}

				if ($user->isGuest() || $refreshtokenFromDB->getUser()->id !== $user->id) {
					throw new AccesstokenInvalidException();
				}

				if (!$refreshtokenFromDB->matchesWithJWT($token)) {
					throw new AccesstokenInvalidException();
				}

				// The token is genuine: the logout (Session::logoutSuccess(), log) is for its user.
				$this->wire('users')->setCurrentUser($user);
				$this->tokenId = $refreshtokenFromDB->getID();
				$this->forgetReplacedRefreshtoken($refreshtokenFromDB);

				if (!$refreshtokenFromDB->delete()) {
					throw new InternalServererrorException('Token could not be removed', 500);
				}
			}
		} catch (\Throwable $e) {
			// todo log
		}

		$this->wire('session')->logout($this->wire('user'));
		return [
			'success' => true
		];
	}

	/**
	 * Checks whether an account may log in and use its tokens. Guest and unpublished accounts may not,
	 * and neither may accounts that Session::allowLogin() rejects (e.g. a role listed in
	 * $config->loginDisabledRoles), as in ProcessWire's own login. Hook after this method to change the rule.
	 *
	 * @param User $user
	 *
	 * @return boolean
	 */
	public function ___isUserAllowed(User $user) {
		if (!$user->id || $user->isGuest()) {
			return false;
		}

		if ($user->isUnpublished()) {
			return false;
		}

		return (bool) $this->wire('session')->allowLogin($user->name, $user);
	}

	/**
	 * Revokes every refresh token (and with it every access token) of a user, in all applications.
	 * Use it e.g. after a password change, when an account is deactivated or deleted, or to log a
	 * user out everywhere. Sessions of the PHP-session authentication are not affected, and single
	 * JWTs stay valid until they expire.
	 *
	 * @param User|int $user User or user ID
	 *
	 * @return int Number of revoked tokens
	 */
	public static function revokeAllTokens(User|int $user): int {
		return (int) self::getInstance()->doRevokeAllTokens($user);
	}

	/**
	 * @param User|int $user User or user ID
	 *
	 * @return int Number of revoked tokens
	 */
	public function ___doRevokeAllTokens($user) {
		$userId = $user instanceof User ? (int) $user->id : (int) $this->wire('sanitizer')->int($user);
		if ($userId < 1) {
			return 0;
		}

		$database = $this->wire('database');
		$query = $database->prepare('SELECT `id` FROM `' . AppApi::tableApptokens . '` WHERE `user_id`=:user_id;');
		$query->execute([':user_id' => $userId]);
		$cache = $this->wire('cache');
		foreach ($query->fetchAll(\PDO::FETCH_COLUMN) as $id) {
			$cache->deleteFor(self::graceCacheNamespace, 'token-' . (int) $id);
		}

		$query = $database->prepare('DELETE FROM `' . AppApi::tableApptokens . '` WHERE `user_id`=:user_id;');
		$query->execute([':user_id' => $userId]);

		return $query->rowCount();
	}

	/**
	 * Grace period in seconds in which a refresh token that was just replaced is still accepted (module setting
	 * "refresh_token_grace_period", 0 = off).
	 *
	 * @return int
	 */
	protected function getGracePeriod() {
		$appApi = $this->wire('modules')->get('AppApi');
		$seconds = $appApi instanceof Module ? (int) $appApi->get('refresh_token_grace_period') : 0;
		return max(0, $seconds);
	}

	/**
	 * Current time for the grace period of replaced refresh tokens.
	 *
	 * @return int
	 */
	protected function ___getGraceTime() {
		return time();
	}

	/**
	 * Remembers the expiration time of a refresh token that was just replaced by a renewal, so that a retry with the
	 * replaced token is accepted during the grace period. Only the expiration time and the end of the grace period
	 * are stored (in WireCache), never the token itself. A later renewal overwrites it, so at most the directly
	 * replaced token is accepted.
	 *
	 * @param Apptoken $refreshtoken
	 * @param int|null $previousExpirationTime
	 */
	protected function rememberReplacedRefreshtoken(Apptoken $refreshtoken, $previousExpirationTime) {
		$gracePeriod = $this->getGracePeriod();
		$name = 'token-' . (int) $refreshtoken->getID();
		$cache = $this->wire('cache');

		if ($gracePeriod < 1) {
			// No extra query without a grace period. An entry left from an earlier grace period no longer
			// matches the current expiration time, so it is never used.
			return;
		}

		if (!is_int($previousExpirationTime) || $previousExpirationTime === $refreshtoken->getExpirationTime()) {
			$cache->deleteFor(self::graceCacheNamespace, $name);
			return;
		}

		$cache->saveFor(self::graceCacheNamespace, $name, [
			'exp' => $previousExpirationTime,
			'current' => $refreshtoken->getExpirationTime(),
			'until' => $this->getGraceTime() + $gracePeriod
		], $gracePeriod + 60);
	}

	/**
	 * @param Apptoken $refreshtoken
	 */
	protected function forgetReplacedRefreshtoken(Apptoken $refreshtoken) {
		$this->wire('cache')->deleteFor(self::graceCacheNamespace, 'token-' . (int) $refreshtoken->getID());
	}

	/**
	 * Checks whether a refresh token JWT is the token that the stored refresh token replaced, and the grace period
	 * has not ended yet.
	 *
	 * @param Apptoken $refreshtoken Stored refresh token
	 * @param object $jwt Decoded refresh token
	 *
	 * @return boolean
	 */
	protected function isReplacedWithinGracePeriod(Apptoken $refreshtoken, $jwt) {
		if ($this->getGracePeriod() < 1 || !is_object($jwt) || !isset($jwt->exp)) {
			return false;
		}

		$replaced = $this->wire('cache')->getFor(self::graceCacheNamespace, 'token-' . (int) $refreshtoken->getID());
		if (!is_array($replaced) || !isset($replaced['exp'], $replaced['current'], $replaced['until'])) {
			return false;
		}

		// Only an entry of the latest renewal counts:
		if ($replaced['current'] !== $refreshtoken->getExpirationTime()) {
			return false;
		}

		if ($jwt->exp !== $replaced['exp'] || $this->getGraceTime() > (int) $replaced['until']) {
			return false;
		}

		// Apart from the expiration time, the token must match the stored one:
		$current = clone $jwt;
		$current->exp = $refreshtoken->getExpirationTime();
		return $refreshtoken->matchesWithJWT($current);
	}

	/**
	 * Returns the stored token with the given token ID of the current application, or null if there is none
	 * (e.g. because it has been revoked).
	 *
	 * @param mixed $tokenID
	 *
	 * @return Apptoken|null
	 */
	protected function findApptoken($tokenID) {
		if (!is_string($tokenID) || $tokenID === '') {
			return null;
		}

		try {
			$apptoken = $this->application->getApptoken($tokenID);
		} catch (ApptokenException $e) {
			return null;
		}

		return $apptoken instanceof Apptoken ? $apptoken : null;
	}

	/**
	 * Whether a checkbox setting of the AppApi module is switched on.
	 *
	 * @param string $name
	 *
	 * @return boolean
	 */
	protected function isSettingActive($name) {
		$appApi = $this->wire('modules')->get('AppApi');
		return $appApi instanceof Module && !empty($appApi->get($name));
	}

	/**
	 * Parameters of the request body: form fields and, for JSON requests, the decoded JSON object.
	 *
	 * @return array
	 */
	protected function ___getRequestBodyParams() {
		$params = is_array($_POST) ? $_POST : [];

		$contentType = $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '');
		if (is_string($contentType) && stripos($contentType, 'application/json') !== false) {
			$json = json_decode((string) @file_get_contents('php://input'), true);
			if (is_array($json)) {
				$params = array_merge($params, $json);
			}
		}

		return $params;
	}

	/**
	 * Removes login credentials (username, email, password) from the request data that were only sent
	 * as query parameters, not in the request body.
	 *
	 * @param mixed $data Request data (query and body merged)
	 * @param array $query Query parameters (format of $_GET)
	 * @param array $body Body parameters
	 *
	 * @return mixed
	 */
	public static function withoutQueryCredentials($data, array $query, array $body) {
		if (!is_object($data)) {
			return $data;
		}

		$data = clone $data;
		foreach (['username', 'email', 'password'] as $key) {
			if (array_key_exists($key, $query) && !array_key_exists($key, $body)) {
				unset($data->{$key});
			}
		}

		return $data;
	}

	/*------------------------------------*\
	Login types
	\*------------------------------------*/
	public function getLogintype($data) {
		$headers = AppApiHelper::getRequestHeaders();

		if (
			isset($data->username) &&
			self::credentialToString($data->username) !== null &&
			!empty($this->wire('sanitizer')->pageName(self::credentialToString($data->username))) &&
			self::isPasswordSubmitted($data)
		) {
			// Authentication via POST-Param:
			return [
				'method' => 'username-password',
				'params' => [
					'username' => $data->username,
					'password' => $data->password
				],
			];
		}

		if (
			isset($data->email) &&
			self::credentialToString($data->email) !== null &&
			!empty($this->wire('sanitizer')->email(self::credentialToString($data->email))) &&
			self::isPasswordSubmitted($data)) {
			// Authentication via POST-Param with email:
			return [
				'method' => 'email-password',
				'params' => [
					'email' => $data->email,
					'password' => $data->password
				],
			];
		}

		// Extract params from headers
		$headersParams = null;
		if (
			!empty($headers['PHP_AUTH_USER']) &&
			!empty($headers['PHP_AUTH_PW'])
		) {
			// Authentication via Authentication-Header:
			$headersParams = (object)[
				'username' => $headers['PHP_AUTH_USER'],
				'password' => $headers['PHP_AUTH_PW']
			];
		}

		if (
			!empty($headers['AUTHORIZATION']) &&
			substr($headers['AUTHORIZATION'], 0, 6) === 'Basic '
		) {
			// Try manually extracting basic auth:
			$authString = base64_decode(substr($headers['AUTHORIZATION'], 6)) ;
			if ($authString) {
				$authParts = explode(':', $authString, 2);
				if (2 === count($authParts)) {
					$headersParams = (object)[
						'username' => $authParts[0],
						'password' => $authParts[1]
					];
				}
			}
		}

		if (
			isset($headersParams->username) &&
			(
				!empty($this->wire('sanitizer')->email($headersParams->username)) ||
				!empty($this->wire('sanitizer')->pageName($headersParams->username))
			) &&
			isset($headersParams->password) &&
			!empty('' . $headersParams->password)
		) {
			return [
				'method' => 'any-password',
				'params' => [
					'username' => $headersParams->username,
					'password' => $headersParams->password
				],
			];
		}

		header('WWW-Authenticate: Basic realm="Access denied"');
		throw new AuthException('Login not successful', 401, ['errorcode' => 'login_not_successful']);
	}

	/**
	 * Checks for Login-Tokens and authenticates the user in ProcessWire
	 */
	public function ___handleAuthentication() {
		if ($this->application->getAuthtype() === Application::authtypeSingleJWT) {
			return $this->handleToken(true);
		} elseif ($this->application->getAuthtype() === Application::authtypeDoubleJWT) {
			return $this->handleToken();
		}
	}

	protected function ___handleToken($singleJwt = false) {
		try {
			$tokenString = $this->getBearerToken();

			if ($tokenString === null || !is_string($tokenString) || empty($tokenString)) {
				$this->clearSession();
				return false;
			}

			// throws exception if token is invalid:
			try {
				$secret = $this->application->getTokenSecret();
				if (!$singleJwt) {
					$secret = $this->application->getAccesstokenSecret();
				}
				$token = JWT::decode($tokenString, new Key($secret, 'HS256'));
			} catch (\Firebase\JWT\ExpiredException $e) {
				throw new AccesstokenExpiredException();
			} catch (\Firebase\JWT\BeforeValidException $e) {
				throw new AccesstokenNotBeforeException();
			} catch (\Throwable $e) {
				throw new AccesstokenInvalidException();
			}

			if (!is_object($token)) {
				throw new AccesstokenInvalidException();
			}

			$userid = $this->wire('sanitizer')->int($token->sub);
			if (empty($userid) || $userid < 1) {
				throw new AccesstokenInvalidException();
			}

			$user = $this->wire('users')->get('id=' . $userid);
			if (!($user instanceof User) || !$user->id) {
				throw new AccesstokenInvalidException();
			}

			// Accounts that may not log in any more (e.g. unpublished) cannot use their tokens:
			if (!$this->isUserAllowed($user)) {
				throw new AccesstokenInvalidException();
			}

			if (!$singleJwt) {
				// Get Refreshtoken that was used to generate this accesstoken:
				$refreshtokenFromDB = $this->findApptoken($token->rtkn ?? null);
				if (!$refreshtokenFromDB instanceof Apptoken || !$refreshtokenFromDB->isValid()) {
					throw new AccesstokenInvalidException();
				}

				if ($user->isGuest() || $refreshtokenFromDB->getUser()->id !== $user->id) {
					throw new AccesstokenInvalidException();
				}

				if (!$refreshtokenFromDB->isAccessible()) {
					throw new RefreshtokenExpiredException();
				}

				if (!$refreshtokenFromDB->matchesWithJWT($token)) {
					throw new AccesstokenInvalidException();
				}

				$refreshtokenFromDB->setLastUsed(time());
				if (!$refreshtokenFromDB->save()) {
					throw new InternalServererrorException('Token could not be saved', 500);
				}

				$this->tokenId = $refreshtokenFromDB->getID();
			}

			$sessionname = session_name();
			if (isset($token->sid)) {
				$sid = $token->sid;
				if (is_string($sid) && strlen($sid) > 0) {
					$_COOKIE[$sessionname] = $sid;
				}
			}

			if (isset($token->sid_challenge)) {
				$sidChallenge = $token->sid_challenge;
				if (is_string($sidChallenge) && strlen($sid) > 0) {
					$_COOKIE[$sessionname . '_challenge'] = $sidChallenge;
				}
			}
			$this->wire('users')->setCurrentUser($user);
		} catch (\Throwable $e) {
			$this->clearSession();
			throw $e;
		}
	}

	public function ___clearSession() {
		$this->wire('users')->setCurrentUser($this->wire('users')->get('guest'));
	}

	/**
	 * Only used for logging the currently used token
	 *
	 * @return void
	 */
	public function getTokenLog() {
		if ($this->tokenId === false) {
			return false;
		}
		return 'Token-ID: ' . $this->tokenId;
	}

	protected function ___getBearerToken() {
		return self::extractBearerToken(
			$this->getAuthorizationHeader(),
			is_array($_GET) ? $_GET : [],
			!@$this->wire('modules')->getConfig('AppApi', 'disable_authorization_query_parameter')
		);
	}

	/**
	 * Extracts the bearer token from the Authorization header or, as a fallback, from the "authorization" query parameter.
	 *
	 * @param mixed $authorizationHeader Value of the Authorization header
	 * @param array $query Query parameters (format of $_GET)
	 * @param boolean $allowQueryParameter Whether the "authorization" query parameter may be used
	 *
	 * @return string|null
	 */
	public static function extractBearerToken($authorizationHeader, array $query = [], $allowQueryParameter = true) {
		if (!empty($authorizationHeader) && is_string($authorizationHeader) && strlen($authorizationHeader) >= 7) {
			if (substr($authorizationHeader, 0, 7) !== 'Bearer ') {
				return null;
			}

			return trim(substr($authorizationHeader, 7));
		}

		// Fallback with "authorization" GET-parameter:
		if ($allowQueryParameter && isset($query['authorization'])) {
			$authorizationHeader = $query['authorization'];

			if ($authorizationHeader === null || !is_string($authorizationHeader) || strlen($authorizationHeader) < 7) {
				return null;
			}

			if (substr($authorizationHeader, 0, 7) !== 'Bearer ') {
				return trim($authorizationHeader);
			}

			return trim(substr($authorizationHeader, 7));
		}

		return null;
	}

	protected function ___getAuthorizationHeader() {
		$headers = AppApiHelper::getRequestHeaders();
		if (!empty($headers['AUTHORIZATION'])) {
			return $headers['AUTHORIZATION'];
		} elseif (!empty($headers['HTTP_AUTHORIZATION'])) {
			return $headers['HTTP_AUTHORIZATION'];
		} elseif (!empty($headers['REDIRECT_HTTP_AUTHORIZATION'])) {
			return $headers['REDIRECT_HTTP_AUTHORIZATION'];
		}

		return null;
	}

	// Make Auth Singleton:
	protected static $mainInstance;

	public static function getInstance() {
		if (self::$mainInstance === null) {
			self::$mainInstance = new Auth();
		}
		return self::$mainInstance;
	}

	// Static functions for Use in Routes:
	public static function login($data) {
		return self::getInstance()->doLogin($data);
	}

	public static function logout() {
		return self::getInstance()->doLogout();
	}

	public static function access() {
		return self::getInstance()->getAccessToken();
	}

	public static function currentUser($data) {
		return self::getInstance()->doCurrentUser($data);
	}
}
