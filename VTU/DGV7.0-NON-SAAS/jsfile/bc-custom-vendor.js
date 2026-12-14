
    function getWebApikey(getElement) {
        var getWebApikey = getElement;
        var webApikeyStatus = document.getElementById("web-apikey-status");
        var webApikeyInput = document.getElementById("web-apikey-input");
        webApikeyInput.value = getWebApikey[getWebApikey.selectedIndex].getAttribute("api-key");
        
        for(x=0; x < webApikeyStatus.options.length; x++){
        	if(webApikeyStatus.options[x].value == getWebApikey[getWebApikey.selectedIndex].getAttribute("api-status")){
        		webApikeyStatus.options[x].selected = true;
        	}
        }
    }
	
	
	function vPCheckoutRef(){
		var checkoutRef = document.getElementById("num-ref");
		if(checkoutRef.value.length < 1){
			var selectUserHttp = new XMLHttpRequest();
			selectUserHttp.open("GET", "../random-vpaid.php");
			selectUserHttp.setRequestHeader("Content-Type", "application/json");
			selectUserHttp.onload = function(){
				if((selectUserHttp.readyState === 4) && (selectUserHttp.status === 200)){
					var jsonDecoded = JSON.parse(selectUserHttp.responseText);
					var jsonText = jsonDecoded.text;
					if(jsonDecoded.status == 200){
						checkoutRef.value = jsonText;
					}else{
						//checkoutRef.value = jsonText;
					}
				}else{
					//checkoutRef.value = "System Error";
				}
			}
			selectUserHttp.send();
		}
	}
	
	function vtickPaymentGateway(getElement, networkName, productID, buttonID, fileExt){
        var getElementFeature = getElement;
        var ispNames = getElementFeature.getAttribute("product-name-array").replaceAll(" ","").split(",");
        var productName = document.getElementById(productID);

        fileExt = (fileExt && fileExt.trim() !== "") ? fileExt : "png";

        for(var x=0; x < ispNames.length; x++){
            var serviceImg = document.getElementById(ispNames[x]+"-lg");
            if (!serviceImg) continue;

            if(ispNames[x] === networkName){
                serviceImg.src = "/asset/"+ispNames[x]+"-marked.jpg";
                serviceImg.style.filter = "none";
                serviceImg.classList.add("selected-gateway");
                serviceImg.classList.remove("br-radius-100px");
                serviceImg.classList.add("br-radius-5px");
                productName.value = networkName;
            }else{
                serviceImg.src = "/asset/"+ispNames[x]+".jpg";
                serviceImg.style.filter = "grayscale(100%) opacity(0.5)";
                serviceImg.classList.remove("selected-gateway");
                serviceImg.classList.remove("br-radius-5px");
                serviceImg.classList.add("br-radius-100px");
            }
        }
        if(ispNames.indexOf(networkName) !== -1){
            vcheckPaymentGatewayDetails(buttonID, "1");
        }
	}
	
	function vcheckPaymentGatewayDetails(buttonID, funID){
        var fundAmount = document.getElementById("fund-amount");
        var productName = document.getElementById("gatewayname");
        var installProduct = document.getElementById(buttonID);
        var productStatus = document.getElementById("product-status-span");
        vPCheckoutRef();

        const updateDisplay = () => {
            var amountToPayField = document.getElementById("amount-to-pay");
            var publicField = document.getElementById("gateway-public");
            var encryptField = document.getElementById("gateway-encrypt");

            if(!amountToPayField || !productName || !productName.value) {
                if(installProduct) { installProduct.style.pointerEvents = "none"; installProduct.style.opacity = "0.7"; }
                return;
            }

            var getProductTag_2 = document.getElementById(productName.value + "-lg");
            if(!getProductTag_2) return;

            var chargeInt = parseFloat(getProductTag_2.getAttribute("gateway-int") || 0);
            var amountVal = parseFloat(fundAmount.value || 0);
            var amountToPay_2 = amountVal + (amountVal * (chargeInt / 100));

            var gateway_public_key = getProductTag_2.getAttribute("gateway-public");
            var gateway_encrypt_key = getProductTag_2.getAttribute("gateway-encrypt");

            if(amountVal > 0 && chargeInt >= 0){
                productStatus.innerHTML = "Amount To Pay is N" + amountToPay_2.toFixed(2);
                amountToPayField.value = amountToPay_2;
                if(publicField) publicField.value = gateway_public_key;
                if(encryptField) encryptField.value = gateway_encrypt_key;

                if(amountVal >= 100) {
                    var gatewayFunc = productName.value + "PaymentGateway();";
                    installProduct.setAttribute("onclick", gatewayFunc);
                    installProduct.style.pointerEvents = "auto";
                    installProduct.style.opacity = "1";
                } else {
                    installProduct.style.pointerEvents = "none";
                    installProduct.style.opacity = "0.7";
                }
            } else {
                productStatus.innerHTML = "Amount To Pay is N0.00";
                installProduct.style.pointerEvents = "none";
                installProduct.style.opacity = "0.7";
            }
        };

        if(funID.trim() == 1){
            updateDisplay();
            fundAmount.removeEventListener('input', updateDisplay);
            fundAmount.addEventListener('input', updateDisplay);
        }else{
            if(funID.trim() == 2 && productName && productName.value){
                var getProductTag = document.getElementById(productName.value + "-lg");
                if(getProductTag) getProductTag.click();
            }
        }
	}
	
function tickProduct(element, networkName, productID, buttonID, fileExt) {
    const productNameInput = document.getElementById(productID);
    const installButton = document.getElementById(buttonID);

    // Find all network images within the same parent container or adjacent siblings
    const parent = element.parentElement;
    const images = parent.querySelectorAll("img[id$='-lg']");
    const allProductNames = Array.from(images).map(img => img.id.replace("-lg", ""));

    fileExt = fileExt || 'png';
    let selectedProducts = productNameInput.value ? productNameInput.value.split(',').filter(p => p) : [];

    if (networkName === 'all') {
        // 'Select All' button was clicked - use product-name-array attribute if available, else use found images
        let targetProducts = element.getAttribute("product-name-array");
        if(targetProducts){
            targetProducts = targetProducts.replaceAll(" ", "").split(",");
        } else {
            targetProducts = allProductNames;
        }

        if (selectedProducts.length === targetProducts.length) {
            selectedProducts = [];
            element.innerText = 'SELECT ALL';
        } else {
            selectedProducts = [...targetProducts];
            element.innerText = 'DESELECT ALL';
        }
    } else {
        // A single product image was clicked
        const productIndex = selectedProducts.indexOf(networkName);
        if (productIndex > -1) {
            selectedProducts.splice(productIndex, 1);
        } else {
            selectedProducts.push(networkName);
        }

        // Try to update the "Select All" button text if it exists in the same scope
        const selectAllBtn = parent.parentElement.querySelector("button[onclick*=\"'all'\"]");
        if(selectAllBtn){
             let targetProducts = selectAllBtn.getAttribute("product-name-array");
             if(targetProducts){
                 targetProducts = targetProducts.replaceAll(" ", "").split(",");
                 selectAllBtn.innerText = (selectedProducts.length === targetProducts.length) ? 'DESELECT ALL' : 'SELECT ALL';
             }
        }
    }

    // Update UI for relevant images
    const productsToUpdate = (networkName === 'all') ? selectedProducts.concat(allProductNames) : [networkName];
    [...new Set(productsToUpdate)].forEach(name => {
        const imageElement = document.getElementById(name + "-lg");
        if (imageElement) {
            if (selectedProducts.includes(name)) {
                imageElement.src = `/asset/${name}-marked.${fileExt}`;
                imageElement.style.filter = "grayscale(0%)";
                imageElement.classList.remove("br-radius-100px");
                imageElement.classList.add("br-radius-5px");
            } else {
                imageElement.src = `/asset/${name}.${fileExt}`;
                imageElement.style.filter = "grayscale(100%)";
                imageElement.classList.remove("br-radius-5px");
                imageElement.classList.add("br-radius-100px");
            }
        }
    });

    productNameInput.value = selectedProducts.join(',');
    if(installButton) {
        installButton.style.pointerEvents = selectedProducts.length > 0 ? "auto" : "none";
        installButton.style.opacity = selectedProducts.length > 0 ? "1" : "0.6";
    }
}
    
    function adminCardsSwitch(){
        var cardIsp = document.getElementById("admin-cards-isp");
        var cardQty = document.getElementById("admin-cards-qty");
        
        if(cardIsp.value.trim() != ""){
        	for(x=0; x < cardQty.options.length; x++){
        		if(cardQty.options[x].getAttribute("product-isp") != null){
        			if(cardQty.options[x].getAttribute("product-isp") == cardIsp.value.trim()){
        				cardQty.options[x].hidden = false;
                        
        					var cardCategoryId = cardIsp.value.trim()+"_"+cardQty.value.trim();
        			}else{
        				cardQty.options[x].hidden = true;
        			}
        		}
                if((x + 1) == cardQty.options.length){
                    adminCardsPopulateValue(cardCategoryId);
                }
        	}
        }
    }

    function adminCardsPopulateValue(cardCategoryId){
        var cardLists = document.getElementById("admin-cards-textarea");
		var cardListsDialCode = document.getElementById("admin-cards-input");
		
        var cardCategoryList = document.getElementById(cardCategoryId);
        var cardCategoryListDialCode = document.getElementById(cardCategoryId+"_dial_code");
        
        cardLists.value = cardCategoryList.value;
        cardListsDialCode.value = cardCategoryListDialCode.value;
    }

    function adminCardsSwitchReset(){
        var cardQty = document.getElementById("admin-cards-qty");
        var cardLists = document.getElementById("admin-cards-textarea");
        cardLists.value = "";
        for(x=0; x < cardQty.options.length; x++){
            if(cardQty.options[x].value == ""){
                cardQty.options[x].hidden = true;
                cardQty.options[x].selected = true;
            }
        }
    }
    
    function adminConfirmUser(){
        var userInput = document.getElementById("share-fund-user");
        var userStatus = document.getElementById("user-status-span");
        if(!userInput || !userStatus)return;
        var username = userInput.value.trim();
        if(username === ""){
            userStatus.textContent = "Awaiting recipient username...";
            userStatus.className = "small fw-bold text-muted";
            adminUserVerification(false);
            return;
        }
        if(window.__bcAdminConfirmUserHttp && typeof window.__bcAdminConfirmUserHttp.abort === "function"){
            try{ window.__bcAdminConfirmUserHttp.abort(); }catch(e){}
        }
        var selectUserHttp = new XMLHttpRequest();
        window.__bcAdminConfirmUserHttp = selectUserHttp;
        selectUserHttp.open("POST", "../select-user.php");
        selectUserHttp.setRequestHeader("Content-Type", "application/json");
        var selectUserHttpBody = JSON.stringify({user: username, request_sender: 'admin'});
        selectUserHttp.onload = function(){
            if(window.__bcAdminConfirmUserHttp !== selectUserHttp)return;
            if((selectUserHttp.readyState === 4) && (selectUserHttp.status === 200)){
                try{
                    var jsonDecoded = JSON.parse(selectUserHttp.responseText);
                    if(jsonDecoded.status == 200){
                        userStatus.textContent = jsonDecoded.text || "";
                        userStatus.className = "small fw-bold text-success";
                        adminUserVerification(true);
                    }else{
                        userStatus.textContent = jsonDecoded.text || jsonDecoded.desc || "User Not Exists";
                        userStatus.className = "small fw-bold text-danger";
                        adminUserVerification(false);
                    }
                }catch(parseErr){
                    userStatus.textContent = "System Error: Cannot Verify User";
                    userStatus.className = "small fw-bold text-danger";
                    adminUserVerification(false);
                }
            }else{
                userStatus.textContent = "System Error: Cannot Verify User";
                userStatus.className = "small fw-bold text-danger";
                adminUserVerification(false);
            }
        };
        selectUserHttp.onerror = function(){
            if(window.__bcAdminConfirmUserHttp !== selectUserHttp)return;
            userStatus.textContent = "Network Error: Cannot Verify User";
            userStatus.className = "small fw-bold text-danger";
            adminUserVerification(false);
        };
        selectUserHttp.send(selectUserHttpBody);
    }
    
    function adminUserVerification(userAccountStatus){
    	var proceedBtn = document.getElementById("proceedBtn");
    	if(proceedBtn){
    		proceedBtn.style.pointerEvents = "auto";
    		proceedBtn.style.opacity = "1";
    	}
    }
    
    function spAdminConfirmVendor(){
        var vendorname = document.getElementById("share-fund-vendor").value;
        
        var vendorStatus = document.getElementById("vendor-status-span");
        var selectVendorHttp = new XMLHttpRequest();
        selectVendorHttp.open("POST", "../select-vendor.php");
        selectVendorHttp.setRequestHeader("Content-Type", "application/json");
        var selectVendorHttpBody = JSON.stringify({vendor: vendorname, request_sender: 'spadmin'});
        selectVendorHttp.onload = function(){
            if((selectVendorHttp.readyState === 4) && (selectVendorHttp.status === 200)){
                var jsonDecoded = JSON.parse(selectVendorHttp.responseText);
                if(vendorname.trim() !== ""){
                    if(jsonDecoded.status == 200){
                        vendorStatus.innerHTML = jsonDecoded.text;
                        spAdminVendorVerification(true);
                    }else{
                        vendorStatus.innerHTML = jsonDecoded.text;
                        spAdminVendorVerification(false);
                    }
                }else{
                    vendorStatus.innerHTML = "Enter Vendor ID";
                    spAdminVendorVerification(false);
                }
            }else{
                vendorStatus.innerHTML = "System Error: Cannot Verify Vendor";
                spAdminVendorVerification(false);
            }
        }
        selectVendorHttp.send(selectVendorHttpBody);
    }
    
    function spAdminVendorVerification(vendorAccountStatus){
        var amount = document.getElementById("share-fund-amount").value.trim();
        var proceedBtn = document.getElementById("proceedBtn");
        
        if((vendorAccountStatus == true) && Number(amount) && (amount.length >= 2) && (amount >= 10) && (amount <= 1999999)){
            proceedBtn.style = "pointer-events: auto;";
        }else{
            proceedBtn.style = "pointer-events: none;";
        }
    }
    
    function adminPaymentOrderStatus(status, reference, user){
    	var statusArray = ["1","2"];
    	var actionArray = {"1":"reject", "2":"accept"};
    	if(Number(status) && (statusArray.indexOf(status) !== -1)){
    		if(confirm("Are you sure you want to "+actionArray[status]+" "+user+"'s payment order?")){
    			window.location.href = "/bc-admin/PaymentOrders.php?order-status="+status+"&order-ref="+reference;
    		}else{
    			alert("Action Cancelled");
    		}
    	}else{
    		alert("Invalid Payment Status");
    	}
    }

    function adminFundTransferRequestStatus(status, reference, user){
    	var statusArray = ["1","2","3"];
    	var actionArray = {"1":"reject", "2":"accept", "3":"reject with no refund for"};
    	if(Number(status) && (statusArray.indexOf(status) !== -1)){
    		if(confirm("Are you sure you want to "+actionArray[status]+" "+user+"'s fund transfer order?")){
    			window.location.href = "/bc-admin/FundTransferRequests.php?order-status="+status+"&order-ref="+reference;
    		}else{
    			alert("Action Cancelled");
    		}
    	}else{
    		alert("Invalid Payment Status");
    	}
    }

    function adminSenderIDStatus(status, senderID, user){
    	var statusArray = ["1","2","3"];
    	var actionArray = {"1":"reject", "2":"accept", "3":"disable"};
    	if(Number(status) && (statusArray.indexOf(status) !== -1)){
    		if(confirm("Are you sure you want to "+actionArray[status]+" "+user+"'s Sender ID Request?")){
    			window.location.href = "/bc-admin/SenderIDRequests.php?sender-id-status="+status+"&sender-id="+senderID;
    		}else{
    			alert("Action Cancelled");
    		}
    	}else{
    		alert("Invalid ID Status");
    	}
    }
    
    // Page-specific secure handlers take precedence over legacy fallbacks.
    if (typeof window.updateUserAccountStatus !== 'function') {
        window.updateUserAccountStatus = function (status, user){
    	// §33: user account actions are POST + CSRF + step-up now (see Users.php sec33OpenUserModal).
    	var statusArray = ["1","2","3"];
    	var actionArray = {"1":"activate", "2":"block", "3":"delete"};
    	if(Number(status) && (statusArray.indexOf(status) !== -1)){
    		if(typeof sec33OpenUserModal === "function"){
                sec33OpenUserModal('status', String(status), 0, user, 'Confirm user action', "Are you sure you want to "+actionArray[status]+" "+user+"'s account? This needs your Security PIN (plus a verification code for every action) and is audited.", 'Confirm');
    		}else{
    			alert("Open the Users page to perform this action securely.");
    		}
    	}else{
    		alert("Invalid Account Status");
    	}
    };
    }

    // Page-specific secure handlers take precedence over legacy fallbacks.
    if (typeof window.updateUserAccountAPIStatus !== 'function') {
        window.updateUserAccountAPIStatus = function (status, user){
    	// §33: see updateUserAccountStatus above.
    	var statusArray = ["1","2"];
    	var actionArray = {"1":"activate", "2":"block"};
    	if(Number(status) && (statusArray.indexOf(status) !== -1)){
    		if(typeof sec33OpenUserModal === "function"){
                sec33OpenUserModal('api', String(status), 0, user, 'Confirm API action', "Are you sure you want to "+actionArray[status]+" "+user+"'s account API Gateway? This needs your Security PIN (plus a verification code for every action) and is audited.", 'Confirm');
    		}else{
    			alert("Open the Users page to perform this action securely.");
    		}
    	}else{
    		alert("Invalid Account API Status");
    	}
    };
    }

    // Page-specific secure handlers take precedence over legacy fallbacks.
    if (typeof window.loginUserAccount !== 'function') {
        window.loginUserAccount = function (idNumber, user){
        if(Number(idNumber) && (idNumber >= 1)){
            if(user.trim() !== ""){
                // §33: impersonation is POST + CSRF + step-up (see Users.php).
                if(typeof sec33OpenUserModal === "function"){
                    sec33OpenUserModal('log', '', idNumber, user, 'Login as User?', "You are about to login to "+user+"'s account. PIN + authenticator code required. Audited.", 'Yes, login');
                }else{
                    alert("Open the Users page to perform this action securely.");
                }
            }else{
                alert("Error: User is missing");
            }
    	}else{
    		alert("Error: Login Failed! Invalid Account ID");
    	}
    };
    }
    
    function getCookieDet(cookieName){
        var getCookie = document.cookie;
        var decodeCookie = decodeURIComponent(getCookie);
        var explodeCookie = decodeCookie.split(";");
        var cookieDetail = "";
        for(i=0; i < explodeCookie.length; i++){
            reExplodeEach = explodeCookie[i].split("=");
            if(reExplodeEach[0].includes(cookieName)){
                cookieDetail += reExplodeEach[1];
            }
        }
        
        if(cookieDetail.trim() == ""){
            return false;
        }else{
            return cookieDetail;
        }
    }

    //Count Cart Items
    setInterval(function(){
        var countCartItems = document.getElementById("count-cart-items");
        if(!countCartItems) return;
        var getCartSpans = document.getElementsByClassName("cart-spans");
        if(getCartSpans.length == 0) return;
        
        var cartUserID = getCartSpans[0].id.replaceAll("cart-", "").split("-")[1];
		var cookieName = window.location.hostname.replaceAll(".","_").replaceAll(":","_") + "_" + cartUserID + "_cart_items";
		
		var getAllCookieReturnVals = getCookieDet(cookieName);
		if(getAllCookieReturnVals == false){
			document.cookie = cookieName + "=;";
			getAllCookieReturnVals = "";
		}else{
			getAllCookieReturnVals = getAllCookieReturnVals;
		}
		var explodeCookieReturnVals = getAllCookieReturnVals.split(" ");
		
        var countItem = 0;
        if(getAllCookieReturnVals.trim() !== ""){
        	for(x=0; x < explodeCookieReturnVals.length; x++){
        		countItem++;
        	}
        }
        countCartItems.innerHTML = countItem;
    }, 1000);
    
    //Reselect Cart Item on Reload
    setTimeout(function(){
        var getCartSpans = document.getElementsByClassName("cart-spans");
        var getCookie = document.cookie;
        var decodeCookie = decodeURIComponent(getCookie);
        for(x=0; x < getCartSpans.length; x++){
            var cartSpanID = getCartSpans[x].id.replaceAll("cart-", "").split("-");
            var cartItemID = cartSpanID[0];
            var cartUserID = cartSpanID[1];
            var cookieName = window.location.hostname.replaceAll(".","_").replaceAll(":","_") + "_" + cartUserID + "_cart_items";
            
            var getAllCookieReturnVals = getCookieDet(cookieName);
            var explodeCookieReturnVals = getAllCookieReturnVals ? getAllCookieReturnVals.split(" ") : [];
            
            var checkItemExists = explodeCookieReturnVals.indexOf(cartItemID);
            if(checkItemExists !== -1){
                getCartSpans[x].innerHTML = '<i class="bi bi-cart-x me-2"></i>REMOVE CART';
                getCartSpans[x].classList.remove("btn-primary");
                getCartSpans[x].classList.add("btn-danger");
            }else{
                getCartSpans[x].innerHTML = '<i class="bi bi-cart-plus me-2"></i>ADD TO CART';
                getCartSpans[x].classList.remove("btn-danger");
                getCartSpans[x].classList.add("btn-primary");
            }
        }
    }, 100);
    
    //Add/Remove Item to Cart
    function addAPIToCart(getCurrentElement, itemID, userID){
        var getCurrentElementTag = getCurrentElement;
        var cartDetailID = itemID + "-" + userID;
        var cookieName = window.location.hostname.replaceAll(".","_").replaceAll(":","_") + "_" + userID + "_cart_items";
        var getAllCookieReturnVals = getCookieDet(cookieName);
        if(getAllCookieReturnVals == false){
        	document.cookie = cookieName + "=;";
        	getAllCookieReturnVals = "";
        }else{
        	getAllCookieReturnVals = getAllCookieReturnVals;
        }
        var explodeCookieReturnVals = getAllCookieReturnVals.split(" ");
        
        var checkItemExists = explodeCookieReturnVals.indexOf(itemID);

        if(checkItemExists == -1){
            addCartItemToBox(cartDetailID);
            getCurrentElementTag.innerHTML = '<i class="bi bi-cart-x me-2"></i>REMOVE CART';
            getCurrentElementTag.classList.remove("btn-primary");
            getCurrentElementTag.classList.add("btn-danger");
        }else{
            if(confirm("Do you want to remove this item from your cart?")){
                removeCartItemToBox(cartDetailID);
                getCurrentElementTag.innerHTML = '<i class="bi bi-cart-plus me-2"></i>ADD TO CART';
                getCurrentElementTag.classList.remove("btn-danger");
                getCurrentElementTag.classList.add("btn-primary");
            }else{
                // alert("Operation Cancelled");
            }
        }
    }

    //Remove Item from Cart
    function removeAPIFromCart(itemID, userID){
        var cartDetailID = itemID + "-" + userID;
        var cookieName = window.location.hostname.replaceAll(".","_").replaceAll(":","_") + "_" + userID + "_cart_items";
        var getAllCookieReturnVals = getCookieDet(cookieName);
        var explodeCookieReturnVals = getAllCookieReturnVals.split(" ");
        
        var checkItemExists = explodeCookieReturnVals.indexOf(itemID);
        if(checkItemExists !== -1){
            if(confirm("Do you want to remove this item from your cart?")){
                removeCartItemToBox(cartDetailID);
                window.location.href = window.location.href;
            }else{
                alert("Operation Cancelled");
            }
        }else{
            alert("Item was not included in cart or has already been removed from cart");
            window.location.href = window.location.href;
        }
    }

    function addCartItemToBox(cartDetailID){
        var expCartDetail = cartDetailID.split("-");
        var cartItemID = expCartDetail[0].trim();
        var cartUserID = expCartDetail[1].trim();
        
        var cookieName = window.location.hostname.replaceAll(".","_").replaceAll(":","_") + "_" + cartUserID + "_cart_items";
                if(getCookieDet(cookieName) !== false){
                    var getAllCookieReturnVals = getCookieDet(cookieName);
                    var explodeCookieReturnVals = getAllCookieReturnVals.split(" ");
                    if(explodeCookieReturnVals.indexOf(cartItemID) == -1){
                        document.cookie = cookieName + "=" + cartItemID + " " + getCookieDet(cookieName).trim() + ";";
                    }
                }else{
                    document.cookie = cookieName + "=" + cartItemID + ";";
                }
    }

    function removeCartItemToBox(cartDetailID){
        var expCartDetail = cartDetailID.split("-");
        var cartItemID = expCartDetail[0].trim();
        var cartUserID = expCartDetail[1].trim();
        var cookieName = window.location.hostname.replaceAll(".","_").replaceAll(":","_") + "_" + cartUserID + "_cart_items";
                if(getCookieDet(cookieName) !== false){
                    var getAllCookieReturnVals = getCookieDet(cookieName);
                    var explodeCookieReturnVals = getAllCookieReturnVals.split(" ");
                    if(explodeCookieReturnVals.indexOf(cartItemID) !== -1){
                        var cartItemSaved = "";
                        for(i=0; i < explodeCookieReturnVals.length; i++){
                            if(explodeCookieReturnVals[i].trim() !== cartItemID){
                                cartItemSaved += explodeCookieReturnVals[i].trim() + " ";
                            }
                        }
                        document.cookie = cookieName + "=" + cartItemSaved.trim() + ";";
                        
                    }
                }else{
                	document.cookie = cookieName + "=;";
                }
    }
    
    
    //Populate Product Price
    function getCSVDetails(columnCount){
        const csvFile = document.getElementById("csv-chooser");
        const selectedCSVFile = csvFile.files[0];
        
        if(selectedCSVFile == null){
            alert("No File Selected");
        }else{
            const selectedFileType = selectedCSVFile.type;
            if(selectedFileType == "text/csv" || (selectedCSVFile.name && selectedCSVFile.name.toLowerCase().endsWith(".csv"))){
                const fileReader = new FileReader();
                fileReader.onload = function(event){
                    const fileContent = event.target.result;
                    const splitFileContent = fileContent.trim().split("\n");
                    const getCSVHeader = splitFileContent[0];
                    const splitCSVHeader = getCSVHeader.split(",");
                    const actualCols = splitCSVHeader.length;
                    const hasLegacyAgent = splitCSVHeader.some(h => h.trim().toLowerCase() === "agent_level");
                    const colOk = (actualCols == columnCount) || (hasLegacyAgent && actualCols == (columnCount + 1));
                    if(colOk){
                        const columnArray = [];
                        const columnIndex = [];
                        const columnDuplicate = [];
                        for(let x = 0; x < splitCSVHeader.length; x++){
                        	if(!columnArray.includes(splitCSVHeader[x].trim())){
                        		columnArray.push(splitCSVHeader[x].trim());
                        		columnIndex.push(x);
                        	}else{
                        		columnDuplicate.push(splitCSVHeader[x])
                        	}
                        }
                        if(columnArray.length == actualCols){
                        	const getProductCodePosition = columnArray.indexOf("product_name");
                        	if(getProductCodePosition != "-1"){
					for(let i = 1; i < splitFileContent.length; i++){
							if(splitFileContent[i].trim() != ""){
								if(splitFileContent[i] != undefined){
									const splitCSVBodyVal = splitFileContent[i].split(",");
                        						if(splitCSVBodyVal.length == actualCols){
										const getProductCode = splitCSVBodyVal[getProductCodePosition].trim();
										for(let j = 0; j < splitCSVBodyVal.length; j++){
											if(j !== getProductCodePosition){
												const colName = columnArray[j].toLowerCase();
												const candidateNames = [colName];
												if (colName === "personal_level") candidateNames.push("smart_level");
												if (colName === "business_level") candidateNames.push("api_level");
												if (colName === "smart_level") candidateNames.push("personal_level");
												if (colName === "api_level") candidateNames.push("business_level");
												let targetEl = null;
												for (const cName of candidateNames) {
													const el = document.getElementById((getProductCode + "_" + cName).toLowerCase());
													if (el != null) { targetEl = el; break; }
												}
												if(targetEl != null){
													targetEl.value = Number(splitCSVBodyVal[j]);
												}
											}
										}
									}
								}
							}
                        		}

                                // Automatically click the "Save All Changes" button after population
                                const saveButton = document.querySelector('button[name="update-price"]');
                                if (saveButton) {
                                    Swal.fire({
                                        title: 'Data Populated',
                                        text: 'CSV data has been populated. Saving changes automatically...',
                                        icon: 'success',
                                        timer: 1500,
                                        showConfirmButton: false
                                    }).then(() => {
                                        saveButton.click();
                                    });
                                } else {
                                    Swal.fire('Data Populated', 'CSV data populated. Please click Save All Changes to apply.', 'success');
                                }
                        	}else{
                        		alert("Product Name Column Missing!");
                        	}
                        }else{
                        	alert("Duplicated Column: "+columnDuplicate.join(", "));
                        }
                    }else{
    											alert("Invalid Column: "+columnCount+" Column Needed");
                    }
                }
                fileReader.readAsText(selectedCSVFile);
            }else{
                alert("File Type Must Be CSV");
            }
        }
    }
    
    function downloadFile(text, filename) {
    	const element = document.createElement('a');
    	element.href = `data:text/csv;charset=utf-8,${encodeURIComponent(text)}`;
    	element.downloadt = filename;
    	element.click();
    }