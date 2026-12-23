# Keep JavascriptInterface methods used by POS WebView
-keepclassmembers class com.foodlab.pos.BluetoothEscPosPrinter {
    @android.webkit.JavascriptInterface <methods>;
}
