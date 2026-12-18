package com.millnexa.millnexa_secure

import android.os.Bundle
import android.view.WindowManager
import io.flutter.embedding.android.FlutterActivity

/**
 * The whole app is a secure window (FLAG_SECURE): Android refuses screenshots and screen recordings of it,
 * casting shows a black screen, and the recent-apps list shows a blank card instead of the mill's data.
 * It is set before anything is drawn, so no frame is ever capturable.
 */
class MainActivity : FlutterActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        window.setFlags(WindowManager.LayoutParams.FLAG_SECURE, WindowManager.LayoutParams.FLAG_SECURE)
        super.onCreate(savedInstanceState)
    }
}
