using System.Text.Json;

namespace Dms.Agent.Core.Transport;

/// <summary>The JSON conventions of requests to the server (web defaults). Shared so that a result that is rewritten before it is sent is written the same way.</summary>
internal static class ApiJson
{
    public static readonly JsonSerializerOptions RequestOptions = new(JsonSerializerDefaults.Web);
}
