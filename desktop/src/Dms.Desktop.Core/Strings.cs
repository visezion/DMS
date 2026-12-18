using System.Globalization;

namespace Dms.Desktop.Core;

/// <summary>The app's own few strings, English and Turkish. Turkish is used when the UI culture is tr.</summary>
public sealed class Strings
{
    public const string AppName = "DMS";

    private static readonly Dictionary<string, (string En, string Tr)> Table = new()
    {
        ["AppTitle"] = ("DMS", "DMS"),
        ["ServerDialogTitle"] = ("DMS server address", "DMS sunucu adresi"),
        ["ServerDialogPrompt"] = ("Enter the address of your DMS server, for example http://server or https://dms.example.", "DMS sunucunuzun adresini girin, örneğin http://sunucu veya https://dms.example."),
        ["Ok"] = ("OK", "Tamam"),
        ["Cancel"] = ("Cancel", "İptal"),
        ["ErrEmpty"] = ("Enter the server address.", "Sunucu adresini girin."),
        ["ErrNotHttp"] = ("The address must start with http:// or https://.", "Adres http:// veya https:// ile başlamalıdır."),
        ["ErrMalformed"] = ("This is not a valid address.", "Bu geçerli bir adres değil."),
        ["ErrNoHost"] = ("The address needs a server name.", "Adreste bir sunucu adı olmalıdır."),
        ["ErrCredentials"] = ("Do not put a user name or password in the address. Sign in on the page instead.", "Adrese kullanıcı adı veya parola yazmayın. Oturumu sayfada açın."),
        ["MenuApp"] = ("&DMS", "&DMS"),
        ["MenuServer"] = ("Server address...", "Sunucu adresi..."),
        ["MenuReload"] = ("Reload", "Yenile"),
        ["MenuBack"] = ("Back", "Geri"),
        ["MenuForward"] = ("Forward", "İleri"),
        ["MenuZoomIn"] = ("Zoom in", "Yakınlaştır"),
        ["MenuZoomOut"] = ("Zoom out", "Uzaklaştır"),
        ["MenuZoomReset"] = ("Reset zoom", "Yakınlaştırmayı sıfırla"),
        ["MenuExit"] = ("Exit", "Çıkış"),
        ["OfflineTitle"] = ("Cannot reach the DMS server", "DMS sunucusuna ulaşılamıyor"),
        ["OfflineBody"] = ("Check your network connection and the server address, then try again.", "Ağ bağlantınızı ve sunucu adresini kontrol edin, sonra yeniden deneyin."),
        ["OfflineServerLabel"] = ("Server", "Sunucu"),
        ["Retry"] = ("Retry", "Yeniden dene"),
        ["ChangeServer"] = ("Change server", "Sunucuyu değiştir"),
        ["RuntimeMissingTitle"] = ("WebView2 Runtime is missing", "WebView2 Çalışma Zamanı bulunamadı"),
        ["RuntimeMissingBody"] = ("DMS Desktop needs the Microsoft Edge WebView2 Runtime, which is free from Microsoft and normally included in Windows 10 and 11. Install the Evergreen Runtime from the Microsoft WebView2 download page, then start the app again.", "DMS Desktop, Microsoft Edge WebView2 Çalışma Zamanı'nı gerektirir. Bu bileşen Microsoft'tan ücretsizdir ve Windows 10 ile 11'de normalde bulunur. Microsoft WebView2 indirme sayfasından Evergreen çalışma zamanını kurun, sonra uygulamayı yeniden başlatın."),
        ["RuntimeMissingName"] = ("Microsoft Edge WebView2 Runtime (Evergreen)", "Microsoft Edge WebView2 Çalışma Zamanı (Evergreen)"),
        ["StartupErrorTitle"] = ("DMS Desktop could not start", "DMS Desktop başlatılamadı"),
        ["BadServerArg"] = ("The --server value is not a valid address. Use http://server or https://dms.example.", "--server değeri geçerli bir adres değil. http://sunucu veya https://dms.example kullanın."),
    };

    public Strings(CultureInfo? culture)
    {
        Culture = culture ?? CultureInfo.InvariantCulture;
        IsTurkish = string.Equals(Culture.TwoLetterISOLanguageName, "tr", StringComparison.OrdinalIgnoreCase);
    }

    public CultureInfo Culture { get; }

    public bool IsTurkish { get; }

    public string this[string key] =>
        Table.TryGetValue(key, out var pair) ? (IsTurkish ? pair.Tr : pair.En) : key;

    public string ForError(ServerAddressError error) => error switch
    {
        ServerAddressError.Empty => this["ErrEmpty"],
        ServerAddressError.NotHttp => this["ErrNotHttp"],
        ServerAddressError.NoHost => this["ErrNoHost"],
        ServerAddressError.HasCredentials => this["ErrCredentials"],
        _ => this["ErrMalformed"],
    };

    public static IReadOnlyCollection<string> Keys => Table.Keys;

    public static (string En, string Tr) Both(string key) => Table[key];
}
