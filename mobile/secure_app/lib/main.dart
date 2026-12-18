// MillNexa secure app: the mill's web app (the PWA) inside an Android window that cannot be captured.
//
// - Screenshots, screen recordings and casting are refused by Android (FLAG_SECURE, set in MainActivity.kt),
//   and the recent-apps list shows a blank card.
// - Only the mill's own site opens inside; any other link opens in the phone's browser.
// - The web app works as in a browser: sign-in, uploads with the camera, and the phone's location for the
//   "only inside the mill" sign-in rule. Files are not saved on the phone: printing and downloads are for
//   the office computer.
//
// The mill's address is built in with --dart-define=SERVER_URL=https://erp.example.com, or asked for on the
// first start (https only) and kept on the phone.
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_inappwebview/flutter_inappwebview.dart';
import 'package:permission_handler/permission_handler.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:url_launcher/url_launcher.dart';

const String builtInServer = String.fromEnvironment('SERVER_URL');
const Color millGreen = Color(0xFF1F4E3D);

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const MillNexaApp());
}

class MillNexaApp extends StatelessWidget {
  const MillNexaApp({super.key});

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'MillNexa',
      debugShowCheckedModeBanner: false,
      theme: ThemeData(colorScheme: ColorScheme.fromSeed(seedColor: millGreen), useMaterial3: true),
      home: const StartScreen(),
    );
  }
}

/// The server's address: built in, or the one typed on the first start.
class StartScreen extends StatefulWidget {
  const StartScreen({super.key});

  @override
  State<StartScreen> createState() => _StartScreenState();
}

class _StartScreenState extends State<StartScreen> {
  String? _server;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final prefs = await SharedPreferences.getInstance();
    final saved = prefs.getString('server');
    setState(() {
      _server = builtInServer.isNotEmpty ? builtInServer : saved;
      _loading = false;
    });
  }

  Future<void> _forget() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove('server');
    await CookieManager.instance().deleteAllCookies();
    setState(() => _server = null);
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) {
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }
    final server = _server;
    if (server == null || server.isEmpty) {
      return ServerScreen(onSaved: (url) => setState(() => _server = url));
    }
    return MillWebView(server: server, onChangeServer: builtInServer.isEmpty ? _forget : null);
  }
}

/// First start: the mill's address (https only).
class ServerScreen extends StatefulWidget {
  const ServerScreen({super.key, required this.onSaved});

  final ValueChanged<String> onSaved;

  @override
  State<ServerScreen> createState() => _ServerScreenState();
}

class _ServerScreenState extends State<ServerScreen> {
  final _controller = TextEditingController(text: 'https://');
  String? _error;

  Future<void> _save() async {
    var text = _controller.text.trim();
    if (!text.startsWith('http')) {
      text = 'https://$text';
    }
    final uri = Uri.tryParse(text);
    if (uri == null || uri.scheme != 'https' || uri.host.isEmpty) {
      setState(() => _error = 'Give the mill\'s https address, e.g. https://erp.yourmill.com');
      return;
    }
    final origin = '${uri.scheme}://${uri.host}${uri.hasPort ? ':${uri.port}' : ''}';
    final prefs = await SharedPreferences.getInstance();
    await prefs.setString('server', origin);
    widget.onSaved(origin);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              const Icon(Icons.lock_outline, size: 56, color: millGreen),
              const SizedBox(height: 16),
              const Text('MillNexa', textAlign: TextAlign.center, style: TextStyle(fontSize: 26, fontWeight: FontWeight.bold, color: millGreen)),
              const SizedBox(height: 8),
              const Text('The mill\'s system in a secure window: screenshots and screen recording are blocked.',
                  textAlign: TextAlign.center),
              const SizedBox(height: 24),
              TextField(
                controller: _controller,
                keyboardType: TextInputType.url,
                autocorrect: false,
                decoration: InputDecoration(labelText: 'Mill\'s address', border: const OutlineInputBorder(), errorText: _error),
                onSubmitted: (_) => _save(),
              ),
              const SizedBox(height: 16),
              FilledButton(onPressed: _save, child: const Padding(padding: EdgeInsets.all(12), child: Text('Open'))),
            ],
          ),
        ),
      ),
    );
  }
}

/// The mill's web app; only its own address opens inside.
class MillWebView extends StatefulWidget {
  const MillWebView({super.key, required this.server, this.onChangeServer});

  final String server;
  final Future<void> Function()? onChangeServer;

  @override
  State<MillWebView> createState() => _MillWebViewState();
}

class _MillWebViewState extends State<MillWebView> {
  InAppWebViewController? _web;
  double _progress = 0;
  String? _failed;

  late final Uri _home = Uri.parse(widget.server);

  bool _isMill(Uri? uri) => uri != null && uri.scheme == _home.scheme && uri.host == _home.host && uri.port == _home.port;

  @override
  void initState() {
    super.initState();
    // Photos for uploads; asked once, on the first start.
    Permission.camera.request();
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        final web = _web;
        if (web != null && await web.canGoBack()) {
          await web.goBack();
        } else {
          await SystemNavigator.pop();
        }
      },
      child: Scaffold(
        body: SafeArea(
          child: Stack(
            children: [
              InAppWebView(
                initialUrlRequest: URLRequest(url: WebUri('${widget.server}/admin')),
                initialSettings: InAppWebViewSettings(
                  javaScriptEnabled: true,
                  domStorageEnabled: true,
                  databaseEnabled: true,
                  geolocationEnabled: true,
                  thirdPartyCookiesEnabled: false,
                  allowFileAccess: false,
                  allowContentAccess: true,
                  supportMultipleWindows: false,
                  useShouldOverrideUrlLoading: true,
                  useOnDownloadStart: true,
                  mediaPlaybackRequiresUserGesture: true,
                  applicationNameForUserAgent: 'MillNexaSecureApp/1.0',
                  // A file chooser (uploads) and the camera, as in the phone's browser.
                  allowFileAccessFromFileURLs: false,
                  allowUniversalAccessFromFileURLs: false,
                ),
                onWebViewCreated: (controller) => _web = controller,
                onProgressChanged: (_, progress) => setState(() => _progress = progress / 100),
                onLoadStart: (_, _) => setState(() => _failed = null),
                // Only the mill's site inside; anything else in the phone's browser.
                shouldOverrideUrlLoading: (controller, action) async {
                  final uri = action.request.url;
                  if (_isMill(uri) || uri == null || uri.scheme == 'about' || uri.scheme == 'blob' || uri.scheme == 'data') {
                    return NavigationActionPolicy.ALLOW;
                  }
                  await launchUrl(uri, mode: LaunchMode.externalApplication);
                  return NavigationActionPolicy.CANCEL;
                },
                // The "only inside the mill" rule: the page asks where the phone is.
                onGeolocationPermissionsShowPrompt: (controller, origin) async {
                  final allowed = _isMill(Uri.tryParse(origin)) && (await Permission.locationWhenInUse.request()).isGranted;
                  return GeolocationPermissionShowPromptResponse(origin: origin, allow: allowed, retain: allowed);
                },
                onPermissionRequest: (controller, request) async {
                  final mill = _isMill(request.origin);
                  return PermissionResponse(resources: request.resources, action: mill ? PermissionResponseAction.GRANT : PermissionResponseAction.DENY);
                },
                // Files are not saved on the phone (they could leave the secure window).
                onDownloadStartRequest: (controller, request) async {
                  if (!context.mounted) return;
                  ScaffoldMessenger.of(context).showSnackBar(const SnackBar(
                      content: Text('Files and printing are for the office computer: the secure app does not save files on the phone.')));
                },
                onReceivedError: (controller, request, error) {
                  if (request.isForMainFrame ?? false) {
                    setState(() => _failed = error.description);
                  }
                },
              ),
              if (_progress < 1) LinearProgressIndicator(value: _progress, color: millGreen, minHeight: 3),
              if (_failed != null)
                Positioned.fill(
                  child: Container(
                    color: Colors.white,
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        const Icon(Icons.wifi_off, size: 48, color: millGreen),
                        const SizedBox(height: 12),
                        Text('The mill\'s system could not be reached.\n${widget.server}', textAlign: TextAlign.center),
                        const SizedBox(height: 16),
                        FilledButton(onPressed: () => _web?.reload(), child: const Text('Try again')),
                        if (widget.onChangeServer != null)
                          TextButton(onPressed: () => widget.onChangeServer!(), child: const Text('Change the mill\'s address')),
                      ],
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
